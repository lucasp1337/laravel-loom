<?php

declare(strict_types=1);

namespace Lucasp\Loom\Query\Internal;

use Illuminate\Support\Arr;
use Lucasp\Loom\Index\DispatchKinds;
use Lucasp\Loom\Index\Index;
use Lucasp\Loom\Index\Model\Dispatch;
use Lucasp\Loom\Query\Dto\ChainCycle;
use Lucasp\Loom\Query\Dto\ChainEdge;
use Lucasp\Loom\Query\Dto\DispatchRef;
use Lucasp\Loom\Query\Dto\EventChain;
use Lucasp\Loom\Query\Dto\JobHop;
use Lucasp\Loom\Query\HandlerKind;
use Lucasp\Loom\Support\Fqcn;

/**
 * Depth-bounded, cycle-safe walk of the event and job dispatch graph.
 * Dispatches are class-level except on routes.
 *
 * @internal
 */
final class ChainWalker
{
    public function __construct(private readonly Index $index) {}

    /**
     * Walks events and jobs level by level: an event expands to its handlers,
     * a job to what it dispatches. Each expanded node costs one level.
     *
     * @param  int  $depth  already clamped by the caller
     * @param  DispatchKinds  $rootKind  `EVENT` or `JOB`
     */
    public function chain(string $root, int $depth, DispatchKinds $rootKind = DispatchKinds::EVENT): EventChain
    {
        /** @var list<ChainEdge|JobHop> $steps */
        $steps = [];
        /** @var list<array{0: DispatchKinds, 1: string}> $reached */
        $reached = [];
        $successors = [];
        $revisits = [];
        $visited = [];
        $frontier = [[$rootKind, $root]];

        for ($level = 0; $level < $depth && $frontier !== []; $level++) {
            $next = [];

            foreach ($frontier as [$kind, $node]) {
                if (isset($visited[$node])) {
                    continue;
                }
                $visited[$node] = true;
                $reached[] = [$kind, $node];

                foreach ($this->expand($kind, $node, $level) as $step) {
                    $steps[] = $step;

                    foreach ($step->dispatches as $dispatch) {
                        if (! self::isHop($dispatch->kind)) {
                            continue;
                        }
                        $successors[$node][$dispatch->target] = true;
                        if (isset($visited[$dispatch->target])) {
                            $revisits[] = [$step->handler, $node, $dispatch->target];
                        } else {
                            $next[] = [$dispatch->kind, $dispatch->target];
                        }
                    }
                }
            }

            $frontier = $next;
        }

        $truncated = collect($frontier)->contains(fn (array $pending): bool => ! isset($visited[$pending[1]])
            && collect($this->expand($pending[0], $pending[1], $depth))->contains(static fn (ChainEdge|JobHop $step): bool => $step instanceof ChainEdge || $step->dispatches !== []));

        // A revisit is a cycle only when the target leads back to the dispatching node.
        $cycles = [];
        foreach ($revisits as [$ref, $node, $target]) {
            if ($this->reaches($successors, $target, $node)) {
                $cycles[$ref.'|'.$target] = new ChainCycle($ref, $target);
            }
        }

        $nodesOf = static fn (DispatchKinds $kind): array => array_values(collect($reached)
            ->filter(static fn (array $node): bool => $node[0] === $kind)
            ->map(static fn (array $node): string => $node[1])
            ->all());

        return new EventChain(
            $root,
            $depth,
            array_values(collect($steps)->whereInstanceOf(ChainEdge::class)->all()),
            $nodesOf(DispatchKinds::EVENT),
            array_values($cycles),
            $truncated,
            array_values(collect($steps)->whereInstanceOf(JobHop::class)->all()),
            $nodesOf(DispatchKinds::JOB),
            $rootKind,
        );
    }

    /** Events and jobs are walked further; mailables and notifications are leaves. */
    public static function isHop(DispatchKinds $kind): bool
    {
        return $kind === DispatchKinds::EVENT || $kind === DispatchKinds::JOB;
    }

    /** @return list<ChainEdge|JobHop> */
    private function expand(DispatchKinds $kind, string $node, int $level): array
    {
        return match ($kind) {
            // The index attributes a job's dispatches to its handle() method
            DispatchKinds::JOB => $this->hopOf($node, $level),
            // One edge per named or closure listener of the event
            default => array_values(Arr::map($this->handlersOf($node), static fn (WalkedHandler $h): ChainEdge => new ChainEdge(
                $node,
                $h->ref,
                $h->kind,
                $h->dispatches,
                $level,
                $h->file,
                $h->line,
            ))),
        };
    }

    /** @return list<JobHop> empty when the job is not indexed */
    private function hopOf(string $jobFqcn, int $level): array
    {
        $job = $this->index->findJob($jobFqcn);

        return $job === null
            ? []
            : [new JobHop($job->fqcn, $job->fqcn.'::handle', $this->refs($job->dispatches), $level, $job->file, $job->line)];
    }

    /** @param  array<string, array<string, true>>  $successors */
    private function reaches(array $successors, string $from, string $to): bool
    {
        $seen = [$from => true];
        $stack = [$from];

        while ($stack !== []) {
            $current = array_pop($stack);
            if ($current === $to) {
                return true;
            }
            foreach (array_keys($successors[$current] ?? []) as $next) {
                if (! isset($seen[$next])) {
                    $seen[$next] = true;
                    $stack[] = $next;
                }
            }
        }

        return false;
    }

    /**
     * Dispatches from `Class::method`, `Class@method` or a bare `Class` (every
     * method), deduplicated on `target|file:line`.
     *
     * @return list<DispatchRef>
     */
    public function dispatchesFrom(string $methodFqcn): array
    {
        [$class, $method] = $this->splitMethod($methodFqcn);

        $out = [];

        foreach ($this->index->routes() as $route) {
            if ($route->controllerFqcn === $class
                && ($method === null || $route->controllerMethod === $method)) {
                array_push($out, ...$route->dispatches);
            }
        }

        foreach ($this->index->listeners() as $listener) {
            if ($listener->fqcn === $class) {
                array_push($out, ...$listener->dispatches);
            }
        }

        foreach ($this->index->observers() as $observer) {
            if ($observer->fqcn === $class) {
                array_push($out, ...$observer->dispatches);
            }
        }

        foreach ($this->index->jobs() as $job) {
            if ($job->fqcn === $class) {
                array_push($out, ...$job->dispatches);
            }
        }

        return $this->dedupe($out);
    }

    /**
     * Named listeners (via `handled_by`) and closure listeners bound to the event.
     *
     * @return list<WalkedHandler>
     */
    private function handlersOf(string $eventFqcn): array
    {
        $handlers = [];
        $seen = [];

        foreach ($this->index->handlersOf($eventFqcn) as $handler) {
            $ref = $handler->listener.'::'.$handler->method;
            if (isset($seen[$ref])) {
                continue;
            }
            $seen[$ref] = true;
            $listener = $this->index->findListener($handler->listener);
            $handlers[] = new WalkedHandler(
                $ref,
                HandlerKind::LISTENER,
                $listener?->file,
                $listener?->line,
                $this->refs($listener !== null ? $listener->dispatches : []),
            );
        }

        foreach ($this->index->closureListeners() as $closure) {
            if ($closure->event === $eventFqcn) {
                $handlers[] = new WalkedHandler(
                    $closure->file.':'.$closure->line,
                    HandlerKind::CLOSURE,
                    $closure->file,
                    $closure->line,
                    $this->refs($closure->dispatches),
                );
            }
        }

        return $handlers;
    }

    /**
     * @param  list<Dispatch>  $dispatches
     * @return list<DispatchRef>
     */
    private function refs(array $dispatches): array
    {
        return array_values(Arr::map($dispatches, DispatchRef::fromDispatch(...)));
    }

    /**
     * @param  list<Dispatch>  $dispatches
     * @return list<DispatchRef>
     */
    private function dedupe(array $dispatches): array
    {
        $seen = [];
        $out = [];
        foreach ($this->refs($dispatches) as $ref) {
            $key = $ref->target.'|'.$ref->file.':'.$ref->line;
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $ref;
            }
        }

        return $out;
    }

    /** @return array{0: string, 1: ?string} */
    private function splitMethod(string $methodFqcn): array
    {
        return Fqcn::splitMember($methodFqcn) ?? [$methodFqcn, null];
    }
}
