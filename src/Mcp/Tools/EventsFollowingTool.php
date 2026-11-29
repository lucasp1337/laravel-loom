<?php

declare(strict_types=1);

namespace Lucasp\Loom\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Lucasp\Loom\Query\ChainDepth;
use Lucasp\Loom\Query\IndexQuery;

/** @internal */
#[Name('events-following')]
#[Description('Follow an event through its handlers, what those handlers dispatch, and the handlers of those events, recursively. Jobs are followed through what their handle() dispatches (job_hops). Returns the transitive handler/dispatch chain rooted at the given event, bounded by depth (1..6, default 3). Mailables and notifications sent along the way are listed as leaves.')]
final class EventsFollowingTool extends LoomTool
{
    public function __construct(private readonly IndexQuery $query) {}

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'event_fqcn' => $schema->string()
                ->description('The fully-qualified class name of the event to follow.')
                ->required(),
            'depth' => $schema->integer()
                ->description('How many handler→dispatch hops to follow (clamped to 1..6).')
                ->default(ChainDepth::DEFAULT),
        ];
    }

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'event_fqcn' => 'required|string',
            'depth' => 'sometimes|integer',
        ]);

        $depth = (int) ($validated['depth'] ?? ChainDepth::DEFAULT);

        return $this->json($this->query->eventChain($validated['event_fqcn'], $depth)->toArray());
    }
}
