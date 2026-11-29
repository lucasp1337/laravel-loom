<?php

declare(strict_types=1);

namespace Lucasp\Loom\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Lucasp\Loom\Mcp\ImpactNoteFormatter;
use Lucasp\Loom\Query\ChangeKind;
use Lucasp\Loom\Query\IndexQuery;

/** @internal */
#[Name('impact-of-change')]
#[Description('Blast-radius report for removing or renaming a class. For an event: who dispatches it, who handles it (named + closure listeners), and the transitive downstream chain, including the mailables and notifications it reaches. For a mailable/notification: the sites that send it. For a listener/job: which events it handles and whether removing it would orphan an event (an event whose only handler is this class); for a job also the transitive downstream chain its dispatches set off. Notes call out what static analysis cannot determine.')]
final class ImpactOfChangeTool extends LoomTool
{
    public function __construct(private readonly IndexQuery $query) {}

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'fqcn' => $schema->string()
                ->description('The fully-qualified class name being changed (event, listener, job, mailable or notification).')
                ->required(),
            'change' => $schema->string()
                ->enum(self::enumValues(ChangeKind::class))
                ->description('The kind of change being made. Affects the framing of the notes only.')
                ->default(ChangeKind::REMOVE->value),
        ];
    }

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'fqcn' => 'required|string',
            'change' => 'sometimes|string',
        ]);

        $fqcn = (string) $validated['fqcn'];
        $rawChange = $validated['change'] ?? ChangeKind::REMOVE->value;
        $change = ChangeKind::tryFrom($rawChange);
        if ($change === null) {
            return $this->unknownValue('change', $rawChange, ChangeKind::class);
        }

        $report = $this->query->impactOfChange($fqcn, $change);

        return $this->json($report->toArray(ImpactNoteFormatter::render(...)));
    }
}
