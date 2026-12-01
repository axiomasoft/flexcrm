<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Presentation;

use FlexCrm\Modules\KnowledgeRag\Application\{DiscloseEvidenceTool, SearchCatalogs, SearchChunks};
use FlexCrm\Modules\McpHub\Contracts\{McpCallContext, OperationInvoker, ToolDescriptor, ToolResult};
use stdClass;

final readonly class RagOperationInvoker implements OperationInvoker
{
    private const array TOOLS = ['kb.search_chunks', 'kb.search_catalogs', 'kb.disclose_evidence'];

    public function __construct(private OperationInvoker $fallback, private SearchChunks $chunks,
        private SearchCatalogs $catalogs, private DiscloseEvidenceTool $disclose) {}

    public function supports(ToolDescriptor $tool): bool
    {
        return in_array($tool->name, self::TOOLS, true) || $this->fallback->supports($tool);
    }

    public function invoke(McpCallContext $context, ToolDescriptor $tool, stdClass $arguments): ToolResult
    {
        return match ($tool->name) {
            'kb.search_chunks' => new ToolResult((object) ['chunks' => $this->chunks->execute($context,
                $arguments->query_text, $arguments->top_k ?? 10)]),
            'kb.search_catalogs' => new ToolResult((object) ['catalogs' => $this->catalogs->execute($context,
                $arguments->query_text, $arguments->top_k ?? 10, $arguments->catalog_code ?? null)]),
            'kb.disclose_evidence' => new ToolResult((object) ['citations' => $this->disclose->execute($context, $arguments->evidence_ids)]),
            default => $this->fallback->invoke($context, $tool, $arguments),
        };
    }
}
