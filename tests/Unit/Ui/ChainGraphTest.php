<?php

declare(strict_types=1);

use Lucasp\Loom\Index\Confidence;
use Lucasp\Loom\Index\DispatchKinds;
use Lucasp\Loom\Query\Dto\ChainEdge;
use Lucasp\Loom\Query\Dto\DispatchRef;
use Lucasp\Loom\Query\Dto\EventChain;
use Lucasp\Loom\Query\Dto\JobHop;
use Lucasp\Loom\Query\HandlerKind;
use Lucasp\Loom\Ui\NodeType;
use Lucasp\Loom\Ui\Support\ChainGraph;

/** @param  list<DispatchRef>  $dispatches */
function chainEdge(string $event, string $handler, array $dispatches = []): ChainEdge
{
    return new ChainEdge($event, $handler, HandlerKind::LISTENER, $dispatches, 0);
}

function eventRef(string $target): DispatchRef
{
    return new DispatchRef($target, DispatchKinds::EVENT, Confidence::HIGH, 'f.php', 1);
}

it('gives two methods of one listener distinct keys', function () {
    $chain = new EventChain('E\\A', 3, [
        chainEdge('E\\A', 'L\\Sub::onA'),
        chainEdge('E\\A', 'L\\Sub::onB'),
    ], ['E\\A']);

    $keys = array_column(ChainGraph::build($chain)['nodes'], 'key');

    expect($keys)->toHaveCount(3)->and(array_unique($keys))->toBe($keys);
});

it('draws a repeated dispatch once and keeps every key unique', function () {
    $chain = new EventChain('E\\A', 3, [
        chainEdge('E\\A', 'L\\X::handle', [eventRef('E\\B'), eventRef('E\\B'), new DispatchRef('J\\Job', DispatchKinds::JOB, Confidence::HIGH, 'f.php', 3), new DispatchRef('J\\Job', DispatchKinds::JOB, Confidence::HIGH, 'f.php', 4)]),
    ], ['E\\A', 'E\\B']);

    $graph = ChainGraph::build($chain);
    $keys = array_column($graph['nodes'], 'key');

    expect($keys)->toHaveCount(4)->and(array_unique($keys))->toBe($keys)
        ->and($graph['edges'])->toHaveCount(3);
});

it('selects only the node at the chosen path', function () {
    $chain = new EventChain('E\\A', 3, [
        chainEdge('E\\A', 'L\\X::handle', [eventRef('E\\B')]),
        chainEdge('E\\B', 'L\\Y::handle'),
    ], ['E\\A', 'E\\B']);

    $selected = fn (?string $key) => array_column(array_filter(ChainGraph::build($chain, [], $key)['nodes'], static fn ($n) => $n['selected']), 'key');

    expect($selected('E\\A>L\\X::handle'))->toBe(['E\\A>L\\X::handle'])
        ->and($selected('nope'))->toBe([]);
});

it('draws mailables and notifications as childless leaves', function () {
    $chain = new EventChain('E\\A', 3, [
        chainEdge('E\\A', 'L\\X::handle', [
            new DispatchRef('M\\Receipt', DispatchKinds::MAILABLE, Confidence::HIGH, 'f.php', 2),
            new DispatchRef('N\\Shipped', DispatchKinds::NOTIFICATION, Confidence::HIGH, 'f.php', 3),
        ]),
    ], ['E\\A']);

    $leaves = array_slice(ChainGraph::build($chain)['nodes'], 2);

    expect(array_column($leaves, 'type'))->toBe([NodeType::MAILABLE->value, NodeType::NOTIFICATION->value])
        ->and(array_column($leaves, 'has_children'))->toBe([false, false]);
});

function jobRef(string $target): DispatchRef
{
    return new DispatchRef($target, DispatchKinds::JOB, Confidence::HIGH, 'f.php', 5);
}

it('draws a walked job with its dispatches as children', function () {
    $chain = new EventChain('E\\A', 3, [
        chainEdge('E\\A', 'L\\X::handle', [jobRef('J\\Send')]),
        chainEdge('E\\B', 'L\\Y::handle'),
    ], ['E\\A', 'E\\B'], jobHops: [
        new JobHop('J\\Send', 'J\\Send::handle', [eventRef('E\\B'), new DispatchRef('M\\Receipt', DispatchKinds::MAILABLE, Confidence::HIGH, 'f.php', 6)], 1),
    ], jobsReached: ['J\\Send']);

    $nodes = collect(ChainGraph::build($chain)['nodes'])->keyBy('key');
    $job = $nodes['E\\A>L\\X::handle>J\\Send'];

    expect($job['type'])->toBe(NodeType::JOB->value)
        ->and($job['method'])->toBe('handle')
        ->and($job['has_children'])->toBeTrue()
        ->and($nodes->keys()->all())->toContain('E\\A>L\\X::handle>J\\Send>E\\B', 'E\\A>L\\X::handle>J\\Send>E\\B>L\\Y::handle', 'E\\A>L\\X::handle>J\\Send>M\\Receipt');
});

it('draws an unwalked job as a leaf and a repeated job as already shown', function () {
    $chain = new EventChain('E\\A', 1, [
        chainEdge('E\\A', 'L\\X::handle', [jobRef('J\\Send')]),
        chainEdge('E\\A', 'L\\Y::handle', [jobRef('J\\Send')]),
    ], ['E\\A']);

    $nodes = array_slice(ChainGraph::build($chain)['nodes'], 1);

    expect(array_column($nodes, 'type'))->toBe([NodeType::LISTENER->value, NodeType::JOB->value, NodeType::LISTENER->value, NodeType::CYCLE->value])
        ->and($nodes[1]['has_children'])->toBeFalse()
        ->and($nodes[1]['method'])->toBeNull();
});

it('roots the graph at a job when the chain starts from one', function () {
    $chain = new EventChain('J\\Poll', 3, [], [], jobHops: [
        new JobHop('J\\Poll', 'J\\Poll::handle', [jobRef('J\\Poll')], 0),
    ], jobsReached: ['J\\Poll'], rootKind: DispatchKinds::JOB);

    $nodes = ChainGraph::build($chain)['nodes'];

    expect(array_column($nodes, 'type'))->toBe([NodeType::JOB->value, NodeType::CYCLE->value])
        ->and($nodes[0]['key'])->toBe('J\\Poll');
});
