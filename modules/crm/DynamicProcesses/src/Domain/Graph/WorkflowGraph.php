<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Domain\Graph;

final readonly class WorkflowGraph
{
    /** @param array{nodes: list<array>, edges: list<array>, expression_schema?: array<string,string>, filter?: array, max_rework_rounds?: int, ...} $document */
    public function __construct(public array $document)
    {
        $nodes = $outgoing = [];
        $start = '';
        foreach ($document['nodes'] as $node) {
            $nodes[$node['id']] = $node;
            if ($node['type'] === 'start') {
                $start = $node['id'];
            }
        }
        foreach ($document['edges'] as $edge) {
            $outgoing[$edge['from']][] = $edge;
        }
        $this->nodes = $nodes;
        $this->outgoing = $outgoing;
        $this->start = $start;
    }

    /** @var array<string,array> */
    public array $nodes;

    /** @var array<string,list<array>> */
    public array $outgoing;

    public string $start;
}
