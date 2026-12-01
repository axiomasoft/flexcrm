<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Application;

use FlexCrm\Modules\KnowledgeRag\Infrastructure\EvidenceTokens;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;

final readonly class DiscloseEvidenceTool
{
    public function __construct(private Candidates $candidates, private BatchAcl $acl,
        private Snippets $snippets, private EvidenceTokens $tokens) {}

    /** @param list<string> $evidenceIds @return list<array{marker: string, snippet: string}> */
    public function execute(McpCallContext $context, array $evidenceIds): array
    {
        $proofs = [];
        foreach ($evidenceIds as $id) {
            $proof = $this->tokens->open($context, $id);
            if ($proof !== null) {
                $proofs[$proof['chunk']] = $proof;
            }
        }

        $rows = $this->candidates->current($context, array_keys($proofs));
        $prepared = [];
        foreach ($rows as $row) {
            if ($row->source_id === $proofs[$row->chunk_id]['source']) {
                $prepared[$row->chunk_id] = $row;
            }
        }
        $decisions = $this->acl->decide($context, array_values($prepared));
        $fresh = [];
        foreach ($this->candidates->current($context, array_keys(array_filter($decisions))) as $row) {
            $fresh[$row->chunk_id] = $row;
        }

        $citations = [];
        foreach ($proofs as $id => $proof) {
            $initial = $prepared[$id] ?? null;
            if ($initial === null || ($decisions[$id] ?? null) === false) {
                $this->candidates->invalidate($context, $proof['source'], (int) ($initial->acl_epoch ?? $proof['epoch']));
                continue;
            }
            if (($decisions[$id] ?? null) !== true) {
                continue;
            }
            $current = $fresh[$id] ?? null;
            if ($current === null || $current->binding_id !== $initial->binding_id || $current->acl_epoch !== $initial->acl_epoch) {
                $this->candidates->invalidate($context, $proof['source'], (int) ($current->acl_epoch ?? $initial->acl_epoch));
                continue;
            }
            $snippet = $this->snippets->read($current);
            if ($snippet !== null) {
                $citations[] = ['marker' => '@@ATOM_'.(count($citations) + 1).'@@', 'snippet' => $snippet];
            }
        }

        return $context->deadline->remainingMs() > 0 ? $citations : [];
    }
}
