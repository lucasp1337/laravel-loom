<?php

use Lucasp\Loom\Index\IndexLoader;

$index = (new IndexLoader)->fromFile('storage/loom/index.json');

$follow = function (string $target, string $indent = '', array $path = []) use (&$follow, $index): void {
    if (in_array($target, $path, true)) {
        echo "{$indent}(cycle)\n";

        return;
    }

    // A job runs its own handle(); an event runs its listener classes, then its closures.
    $job = $index->findJob($target);
    $handlers = $job !== null
        ? collect(["{$job->fqcn}::handle" => $job->dispatches])
        : collect($index->handlersOf($target))
            ->mapWithKeys(fn ($handler) => [
                "{$handler->listener}::{$handler->method}" => $index->findListener($handler->listener)?->dispatches ?? [],
            ])
            ->merge(collect($index->closureListeners())->where('event', $target)->mapWithKeys(fn ($closure) => [
                "closure at {$closure->file}:{$closure->line}" => $closure->dispatches,
            ]));

    foreach ($handlers as $handler => $dispatches) {
        echo "{$indent}{$handler}\n";
        foreach ($dispatches as $dispatch) {
            echo "{$indent}  → {$dispatch->kind->value} {$dispatch->target}\n";
            $follow($dispatch->target, "{$indent}    ", [...$path, $target]);
        }
    }
};

$follow('App\Events\OrderPlaced');
