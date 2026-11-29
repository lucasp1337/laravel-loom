<?php

declare(strict_types=1);

namespace Lucasp\Loom\Query\Dto;

use Illuminate\Support\Arr;

/**
 * A job reached in a chain, with what it dispatches. `handler` is the job's
 * `handle` method, where the index attributes those dispatches. `handler`,
 * `file`/`line` and `level` are not part of `toArray()`.
 *
 * @internal
 */
final readonly class JobHop
{
    /** @param  list<DispatchRef>  $dispatches */
    public function __construct(
        public string $job,
        public string $handler,
        public array $dispatches,
        public int $level,
        public ?string $file = null,
        public ?int $line = null,
    ) {}

    /** @return array{job: string, dispatches: array<array-key, array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'job' => $this->job,
            'dispatches' => Arr::map($this->dispatches, static fn (DispatchRef $d): array => $d->toArray()),
        ];
    }
}
