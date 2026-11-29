<?php

declare(strict_types=1);

namespace Lucasp\Loom\Query\Dto;

use Illuminate\Support\Arr;
use Lucasp\Loom\Index\DispatchKinds;

/**
 * Transitive handler/dispatch chain rooted at an event (or, from a method, at
 * a job it dispatches), bounded by depth. Jobs are hops: their own dispatches
 * are followed like a handler's. Mailables and notifications are leaves:
 * reached, never expanded.
 *
 * @internal
 */
final readonly class EventChain
{
    /**
     * @param  list<ChainEdge>  $edges
     * @param  list<string>  $eventsReached
     * @param  list<ChainCycle>  $cycles
     * @param  bool  $truncated  events or jobs remain unexpanded because the depth bound was hit
     * @param  list<JobHop>  $jobHops
     * @param  list<string>  $jobsReached
     */
    public function __construct(
        public string $root,
        public int $depth,
        public array $edges,
        public array $eventsReached,
        public array $cycles = [],
        public bool $truncated = false,
        public array $jobHops = [],
        public array $jobsReached = [],
        public DispatchKinds $rootKind = DispatchKinds::EVENT,
    ) {}

    /**
     * Distinct targets of one kind that the walked handlers and jobs dispatch.
     *
     * @return list<string>
     */
    public function reached(DispatchKinds $kind): array
    {
        return DispatchRef::targetsOf(collect($this->edges)
            ->flatMap(static fn (ChainEdge $e): array => $e->dispatches)
            ->merge(collect($this->jobHops)->flatMap(static fn (JobHop $h): array => $h->dispatches)), $kind);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'root' => $this->root,
            'depth' => $this->depth,
            'edges' => Arr::map($this->edges, static fn (ChainEdge $e): array => $e->toArray()),
            'job_hops' => Arr::map($this->jobHops, static fn (JobHop $h): array => $h->toArray()),
            'events_reached' => $this->eventsReached,
            'jobs_reached' => $this->jobsReached,
            'mailables_reached' => $this->reached(DispatchKinds::MAILABLE),
            'notifications_reached' => $this->reached(DispatchKinds::NOTIFICATION),
            'cycles' => Arr::map($this->cycles, static fn (ChainCycle $c): array => $c->toArray()),
            'truncated' => $this->truncated,
        ];
    }
}
