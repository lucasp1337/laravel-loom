<?php

declare(strict_types=1);

namespace Lucasp\Loom\Query\Dto;

/**
 * A handler dispatching an event or job that leads back to the dispatching
 * node. The walk does not descend into it again.
 *
 * @internal
 */
final readonly class ChainCycle
{
    public function __construct(
        public string $fromHandler,
        public string $backTo,
    ) {}

    /** @return array{from_handler: string, back_to: string} */
    public function toArray(): array
    {
        return ['from_handler' => $this->fromHandler, 'back_to' => $this->backTo];
    }
}
