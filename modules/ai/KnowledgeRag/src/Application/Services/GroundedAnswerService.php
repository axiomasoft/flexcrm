<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Application\Services;

use AgenToolsPlatform\Laravel\Plugins\Phase;
use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Security\UntrustedContentSanitizer;

/**
 * Grounded answer context assembler ensuring Zero-Lag Wire ACL decisions are applied
 * BEFORE any chunk excerpt enters LLM prompt context, wrapped in `Phase::ContextData`
 * spotlighting with monotonic taint elevation (`U_INTERNAL_CONTENT` / `UNTRUSTED_INTERNAL_TEXT`).
 */
final readonly class GroundedAnswerService
{
    public const string TAINT_INTERNAL_TEXT = 'UNTRUSTED_INTERNAL_TEXT';
    public const string TAINT_EXTERNAL_UNTRUSTED = 'U_EXTERNAL_UNTRUSTED';

    /**
     * @param Closure(string, string): string $piiMasker
     *        `(string $companyId, string $text): string` masks PII before LLM context assembly
     */
    public function __construct(
        private UntrustedContentSanitizer $sanitizer,
        private Closure $piiMasker,
    ) {}

    /**
     * Filters SQL pre-filtered candidates strictly by `$aclDecisions` (silent exclusion on false/missing)
     * and constructs spotlighted `Phase::ContextData` blocks for the LLM.
     *
     * @param list<array<string, mixed>> $candidates
     * @param array<string, bool> $aclDecisions
     * @return array{
     *   authorized_chunks: list<array{
     *     chunk_id: string,
     *     document_id: string,
     *     binding_id: string,
     *     source_system: string,
     *     source_entity_id: string,
     *     acl_epoch: int,
     *     snippet: string,
     *     taint_level: string
     *   }>,
     *   grounded_blocks: list<array{
     *     phase: string,
     *     chunk_id: string,
     *     taint_level: string,
     *     text: string
     *   }>,
     *   excluded_count: int,
     *   taint_level: ?string
     * }
     */
    #[\NoDiscard]
    public function buildGroundedContext(
        string $companyId,
        array $candidates,
        array $aclDecisions,
        int $topK,
    ): array {
        if ($topK < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'knowledge.invalid_top_k',
                detail: 'top_k must be >= 1.',
                httpStatusOverride: 422,
            );
        }

        $nonce = bin2hex(random_bytes(16));
        $authorized = [];
        $groundedBlocks = [];
        $excludedCount = 0;
        $highestTaint = null;

        foreach ($candidates as $candidate) {
            $chunkId = (string) ($candidate['chunk_id'] ?? '');
            if ($chunkId === '' || ($aclDecisions[$chunkId] ?? false) !== true) {
                ++$excludedCount;

                continue;
            }

            if (count($authorized) >= $topK) {
                continue;
            }

            $rawText = (string) ($candidate['content_text'] ?? $candidate['snippet'] ?? '');
            $cleaned = $this->sanitizer->clean($rawText);
            $masked = ($this->piiMasker)($companyId, $cleaned);

            $taint = ($candidate['taint_level'] ?? null) === self::TAINT_EXTERNAL_UNTRUSTED
                ? self::TAINT_EXTERNAL_UNTRUSTED
                : self::TAINT_INTERNAL_TEXT;
            if ($highestTaint === null || $taint === self::TAINT_EXTERNAL_UNTRUSTED) {
                $highestTaint = $taint;
            }

            $authorized[] = [
                'chunk_id' => $chunkId,
                'document_id' => (string) ($candidate['document_id'] ?? ''),
                'binding_id' => (string) ($candidate['binding_id'] ?? ''),
                'source_system' => (string) ($candidate['source_system'] ?? 'vaulter'),
                'source_entity_id' => (string) ($candidate['source_entity_id'] ?? ''),
                'acl_epoch' => (int) ($candidate['acl_epoch'] ?? 0),
                'snippet' => $masked,
                'taint_level' => $taint,
            ];

            $groundedBlocks[] = [
                'phase' => Phase::ContextData->value,
                'chunk_id' => $chunkId,
                'taint_level' => $taint,
                'text' => sprintf(
                    '<untrusted_context nonce="%s" chunk_id="%s" taint="%s">%s</untrusted_context>',
                    $nonce,
                    htmlspecialchars($chunkId, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
                    $taint,
                    htmlspecialchars($masked, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
                ),
            ];
        }

        return [
            'authorized_chunks' => $authorized,
            'grounded_blocks' => $groundedBlocks,
            'excluded_count' => $excludedCount,
            'taint_level' => $highestTaint,
        ];
    }
}
