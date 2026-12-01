<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Application;

use FlexCrm\Modules\KnowledgeRag\Infrastructure\EvidenceTokens;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;

final readonly class SearchChunks
{
    public function __construct(private Candidates $candidates, private BatchAcl $acl,
        private Snippets $snippets, private EvidenceTokens $tokens) {}

    /** @return list<array{evidence_id: string, snippet: string, taint_level: string, taint_flags: list<string>}> */
    public function execute(McpCallContext $context, string $query, int $topK, ?string $folder = null): array
    {
        $rows = $this->candidates->search($context, $query, min($topK * 4, 80), $folder);
        $allowed = $this->acl->decide($context, $rows);
        $current = [];
        foreach ($this->candidates->current($context, array_keys(array_filter($allowed))) as $row) {
            $current[$row->chunk_id] = $row;
        }

        $hits = [];
        foreach ($rows as $row) {
            $fresh = $current[$row->chunk_id] ?? null;
            if ($fresh === null || $row->binding_id !== $fresh->binding_id || $row->acl_epoch !== $fresh->acl_epoch) {
                continue;
            }
            $snippet = $this->snippets->read($fresh);
            if ($snippet === null) {
                continue;
            }
            $flags = json_decode($fresh->taint_flags, true, flags: JSON_THROW_ON_ERROR);
            $hits[] = [
                'evidence_id' => $this->tokens->issue($context, $fresh),
                'snippet' => $snippet,
                'taint_level' => $fresh->taint_level,
                'taint_flags' => array_values(array_filter($flags, 'is_string')),
            ];
            if (count($hits) === $topK) {
                break;
            }
        }

        return $context->deadline->remainingMs() > 0 ? $hits : [];
    }
}
