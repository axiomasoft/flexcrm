<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure;

use AgenToolsPlatform\Laravel\Plugins\Phase;
use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Application\Services\TaintPolicyEvaluator;
use FlexCrm\Modules\AgentRuntime\Domain\TaintLevel;

/**
 * Spotlighting envelope over `AgenToolsPlatform\Laravel\Plugins\Phase::ContextData` (`ADR-N32`, `03 §4.1`).
 *
 * Wraps untrusted content from emails, CRM deals/tasks, `KnowKit` RAG chunks, `Vaulter` documents,
 * and `Messenger` messages inside a compact per-run HMAC-delimited `Phase::ContextData` envelope
 * (~1.01x token overhead) and monotonically joins `run_taint_level` to at least
 * `UNTRUSTED_INTERNAL_TEXT` (or `UNTRUSTED_EXTERNAL` for external emails/webhooks/omnichannel).
 */
final readonly class ContextSpotlighter
{
    public const int MIN_HMAC_SECRET_BYTES = 16;
    public const int DELIMITER_HEX_LENGTH = 16;

    /**
     * Zero-width / bidi spoofing Unicode code points stripped before spotlighting.
     */
    private const string INVISIBLE_CHARS_PATTERN = '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{E0000}-\x{E007F}\x{FEFF}]/u';

    /**
     * @param Closure(string, string, string): string $runHmacSecretProvider
     *        `(string $accountId, string $companyId, string $runId): string` returning >= 16-byte per-run/tenant HMAC secret.
     */
    public function __construct(
        private Closure $runHmacSecretProvider,
        private TaintPolicyEvaluator $taintPolicyEvaluator = new TaintPolicyEvaluator(),
    ) {}

    /**
     * Derives the cryptographic per-run HMAC delimiter bound to `(accountId, companyId, runId)`.
     */
    #[\NoDiscard]
    public function deriveRunDelimiter(string $accountId, string $companyId, string $runId): string
    {
        if ($accountId === '' || $companyId === '' || $runId === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.spotlighting_scope_invalid',
                detail: 'ContextSpotlighter requires non-empty account_id, company_id, and run_id.',
                httpStatusOverride: 422,
            );
        }

        $secret = ($this->runHmacSecretProvider)($accountId, $companyId, $runId);
        if (strlen($secret) < self::MIN_HMAC_SECRET_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.spotlighting_hmac_secret_invalid',
                detail: sprintf(
                    'S11 Violation: ContextSpotlighter HMAC secret must be at least %d bytes.',
                    self::MIN_HMAC_SECRET_BYTES,
                ),
                httpStatusOverride: 503,
            );
        }

        $digest = hash_hmac('sha256', $accountId.'|'.$companyId.'|'.$runId, $secret);

        return substr($digest, 0, self::DELIMITER_HEX_LENGTH);
    }

    /**
     * Constant-time verification of a spotlighting per-run HMAC delimiter.
     */
    #[\NoDiscard]
    public function verifyDelimiter(
        string $accountId,
        string $companyId,
        string $runId,
        string $candidateDelimiter,
    ): bool {
        $expected = $this->deriveRunDelimiter($accountId, $companyId, $runId);

        return hash_equals($expected, $candidateDelimiter);
    }

    /**
     * Spotlights a single untrusted data item in `Phase::ContextData` and monotonically raises `runTaintLevel`.
     *
     * @return array{
     *   phase: string,
     *   phase_enum: Phase,
     *   source_kind: string,
     *   source_taint: TaintLevel,
     *   previous_taint: TaintLevel,
     *   run_taint: TaintLevel,
     *   delimiter_hmac: string,
     *   wrapped_content: string,
     *   raw_bytes: int,
     *   wrapped_bytes: int,
     *   overhead_bps: int
     * }
     */
    #[\NoDiscard]
    public function spotlight(
        string $accountId,
        string $companyId,
        string $runId,
        TaintLevel $currentRunTaint,
        string $sourceKind,
        #[\SensitiveParameter] string $content,
        ?TaintLevel $explicitSourceTaint = null,
    ): array {
        $delimiter = $this->deriveRunDelimiter($accountId, $companyId, $runId);
        $resolvedSourceTaint = $explicitSourceTaint ?? $this->taintPolicyEvaluator->resolveSourceTaint($sourceKind);

        // ContextSpotlighter always raises untrusted data sources to at least UNTRUSTED_INTERNAL_TEXT.
        $effectiveSourceTaint = $resolvedSourceTaint->join(TaintLevel::UntrustedInternalText);
        $nextRunTaint = $currentRunTaint->join($effectiveSourceTaint);

        $cleaned = $this->neutralizeDelimiterBreakout($content, $delimiter);

        // Compact envelope keeping overhead ~1.01x on standard context chunks.
        $openTag = sprintf('<ctx:%s>', $delimiter);
        $closeTag = sprintf('</ctx:%s>', $delimiter);
        $wrapped = $openTag.$cleaned.$closeTag;

        $rawBytes = strlen($cleaned);
        $wrappedBytes = strlen($wrapped);
        $overheadBps = $rawBytes > 0 ? intdiv($wrappedBytes * 10_000, $rawBytes) : 10_000;

        return [
            'phase' => Phase::ContextData->value,
            'phase_enum' => Phase::ContextData,
            'source_kind' => $sourceKind,
            'source_taint' => $effectiveSourceTaint,
            'previous_taint' => $currentRunTaint,
            'run_taint' => $nextRunTaint,
            'delimiter_hmac' => $delimiter,
            'wrapped_content' => $wrapped,
            'raw_bytes' => $rawBytes,
            'wrapped_bytes' => $wrappedBytes,
            'overhead_bps' => $overheadBps,
        ];
    }

    /**
     * Spotlights an ordered sequence of sources while latching the monotonic `TaintLevel`.
     *
     * @param list<array{source_kind: string, content: string, explicit_taint?: TaintLevel}> $sources
     * @return array{
     *   phase: string,
     *   delimiter_hmac: string,
     *   initial_taint: TaintLevel,
     *   run_taint: TaintLevel,
     *   items: list<array{
     *     phase: string,
     *     phase_enum: Phase,
     *     source_kind: string,
     *     source_taint: TaintLevel,
     *     previous_taint: TaintLevel,
     *     run_taint: TaintLevel,
     *     delimiter_hmac: string,
     *     wrapped_content: string,
     *     raw_bytes: int,
     *     wrapped_bytes: int,
     *     overhead_bps: int
     *   }>
     * }
     */
    #[\NoDiscard]
    public function spotlightBatch(
        string $accountId,
        string $companyId,
        string $runId,
        TaintLevel $initialRunTaint,
        array $sources,
    ): array {
        $delimiter = $this->deriveRunDelimiter($accountId, $companyId, $runId);
        $currentTaint = $initialRunTaint;
        $wrappedItems = [];

        foreach ($sources as $source) {
            $item = $this->spotlight(
                accountId: $accountId,
                companyId: $companyId,
                runId: $runId,
                currentRunTaint: $currentTaint,
                sourceKind: $source['source_kind'],
                content: $source['content'],
                explicitSourceTaint: $source['explicit_taint'] ?? null,
            );
            $currentTaint = $item['run_taint'];
            $wrappedItems[] = $item;
        }

        return [
            'phase' => Phase::ContextData->value,
            'delimiter_hmac' => $delimiter,
            'initial_taint' => $initialRunTaint,
            'run_taint' => $currentTaint,
            'items' => $wrappedItems,
        ];
    }

    private function neutralizeDelimiterBreakout(#[\SensitiveParameter] string $content, string $delimiter): string
    {
        if (! mb_check_encoding($content, 'UTF-8')) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_context_encoding',
                detail: 'ContextSpotlighter rejected non-UTF-8 content.',
                httpStatusOverride: 400,
            );
        }

        $stripped = preg_replace(self::INVISIBLE_CHARS_PATTERN, '', $content);
        if (! is_string($stripped)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_context_encoding',
                detail: 'Failed to sanitize invisible Unicode characters in spotlighted context.',
                httpStatusOverride: 400,
            );
        }

        // Neutralize any forged close/open delimiter tags targeting this run's HMAC boundary.
        $neutralized = str_ireplace(
            ['</ctx:'.$delimiter.'>', '<ctx:'.$delimiter.'>'],
            ['&lt;/ctx:'.$delimiter.'&gt;', '&lt;ctx:'.$delimiter.'&gt;'],
            $stripped,
        );

        return (string) preg_replace('/<(\/?)ctx:[0-9a-f]{8,64}>/i', '&lt;$1ctx:redacted&gt;', $neutralized);
    }
}
