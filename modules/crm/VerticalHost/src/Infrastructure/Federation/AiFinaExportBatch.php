<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use FlexChassis\Kernel\Json\JcsCanonicalizer;

/**
 * Batch of Account 62 (`62%`) receivables intents returned by `AiFinaExportPort::pullAccount62Batch()`.
 */
final readonly class AiFinaExportBatch
{
    /**
     * @param list<array<string, mixed>> $items
     */
    public function __construct(
        public string $accountId,
        public string $companyId,
        public string $streamCode,
        public array $items,
        public int $nextCursorSeq,
        public string $batchReceiptSha256,
    ) {}

    /**
     * Computes deterministic RFC 8785 JCS SHA-256 receipt over ordered batch items (`zeroFloat = true`).
     *
     * @param list<array<string, mixed>> $items
     */
    #[\NoDiscard]
    public static function computeReceiptSha256(array $items, ?JcsCanonicalizer $canonicalizer = null): string
    {
        $jcs = $canonicalizer ?? new JcsCanonicalizer();
        $normalized = array_map(
            static fn (array $item): array => [
                'cursor_seq' => (int) ($item['cursor_seq'] ?? 0),
                'operation_id' => (string) ($item['operation_id'] ?? ''),
                'idempotency_key' => (string) ($item['idempotency_key'] ?? ''),
                'document_revision' => (int) ($item['document_revision'] ?? 1),
                'accounting_account_code' => (string) ($item['accounting_account_code'] ?? ''),
                'total_gross_minor' => (int) ($item['total_gross_minor'] ?? 0),
                'payload_jcs_sha256' => (string) ($item['payload_jcs_sha256'] ?? ''),
            ],
            $items,
        );

        return hash('sha256', $jcs->canonicalizeValue($normalized, true));
    }
}
