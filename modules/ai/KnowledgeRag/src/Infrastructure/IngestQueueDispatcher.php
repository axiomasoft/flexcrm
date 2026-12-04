<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Backpressure-enforced ingestion dispatcher routing lightweight documents (< 64 KB) to `knk-fast-text`
 * (SLA < 3s) and heavy/OCR documents (Docling + Tesseract RU/EN, <= 50 MB, <= 150 pages) to `knk-heavy-ocr`
 * with max 2 concurrent OCR jobs per tenant (`S04`/`S18`).
 */
final readonly class IngestQueueDispatcher
{
    public const string QUEUE_FAST_TEXT = 'knk-fast-text';
    public const string QUEUE_HEAVY_OCR = 'knk-heavy-ocr';

    public const int FAST_TEXT_MAX_BYTES = 65_536;          // < 64 KB
    public const int FAST_TEXT_SLA_MS = 3_000;              // < 3s
    public const int HEAVY_OCR_MAX_BYTES = 52_428_800;      // <= 50 MB
    public const int HEAVY_OCR_MAX_PAGES = 150;             // <= 150 pages
    public const int MAX_CONCURRENT_OCR_PER_TENANT = 2;     // max 2 concurrent OCR per tenant

    /** @var list<string> */
    public const array OCR_LANGUAGES = ['rus', 'eng'];

    /**
     * @param Closure(string, string): ?string $ocrSlotAcquirer
     *        Atomically acquires 1 of at most 2 tenant OCR slots `(companyId, documentId): ?slotToken`.
     * @param Closure(string, array<string, mixed>): void $queuePublisher
     *        Publishes ingestion payload to `$queueName`.
     * @param Closure(): int $transactionLevelProbe
     */
    public function __construct(
        private Closure $ocrSlotAcquirer,
        private Closure $queuePublisher,
        private Closure $transactionLevelProbe,
    ) {}

    /**
     * Validates document bounds and dispatches to `knk-fast-text` or `knk-heavy-ocr`.
     *
     * @return array{
     *   queue: string,
     *   sla_ms: ?int,
     *   ocr_slot_token: ?string,
     *   languages: list<string>
     * }
     */
    #[\NoDiscard]
    public function dispatch(
        string $accountId,
        string $companyId,
        string $documentId,
        string $mimeType,
        int $byteSize,
        int $pageCount = 1,
        bool $requiresOcr = false,
    ): array {
        $txLevel = ($this->transactionLevelProbe)();
        if ($txLevel !== 0) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'knowledge.transaction_active_during_dispatch',
                detail: sprintf('S04 violation: ingest queue dispatch requires Tx0 (transactionLevel=%d).', $txLevel),
                retryable: true,
                httpStatusOverride: 503,
            );
        }

        if ($byteSize < 1 || $byteSize > self::HEAVY_OCR_MAX_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'knowledge.ingest_size_exceeded',
                detail: sprintf('Document byte size %d exceeds allowed range [1..%d] (<= 50 MB).', $byteSize, self::HEAVY_OCR_MAX_BYTES),
                httpStatusOverride: 422,
            );
        }

        $isTextFastEligible = ! $requiresOcr
            && $byteSize < self::FAST_TEXT_MAX_BYTES
            && in_array($mimeType, ['text/plain', 'text/markdown', 'application/json'], true);

        if ($isTextFastEligible) {
            ($this->queuePublisher)(self::QUEUE_FAST_TEXT, [
                'account_id' => $accountId,
                'company_id' => $companyId,
                'document_id' => $documentId,
                'mime_type' => $mimeType,
                'byte_size' => $byteSize,
                'sla_ms' => self::FAST_TEXT_SLA_MS,
            ]);

            return [
                'queue' => self::QUEUE_FAST_TEXT,
                'sla_ms' => self::FAST_TEXT_SLA_MS,
                'ocr_slot_token' => null,
                'languages' => [],
            ];
        }

        if ($pageCount < 1 || $pageCount > self::HEAVY_OCR_MAX_PAGES) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'knowledge.ingest_pages_exceeded',
                detail: sprintf('OCR document page count %d exceeds allowed range [1..%d].', $pageCount, self::HEAVY_OCR_MAX_PAGES),
                httpStatusOverride: 422,
            );
        }

        $slotToken = ($this->ocrSlotAcquirer)($companyId, $documentId);
        if ($slotToken === null || $slotToken === '') {
            throw new DomainProblem(
                category: ProblemCategory::RateLimited,
                errorCode: 'knowledge.ocr_backpressure_exceeded',
                detail: sprintf(
                    'Tenant %s reached maximum concurrent OCR limit (%d) on %s.',
                    $companyId,
                    self::MAX_CONCURRENT_OCR_PER_TENANT,
                    self::QUEUE_HEAVY_OCR,
                ),
                retryable: true,
                httpStatusOverride: 429,
                retryAfterSeconds: 5,
            );
        }

        ($this->queuePublisher)(self::QUEUE_HEAVY_OCR, [
            'account_id' => $accountId,
            'company_id' => $companyId,
            'document_id' => $documentId,
            'mime_type' => $mimeType,
            'byte_size' => $byteSize,
            'page_count' => $pageCount,
            'ocr_slot_token' => $slotToken,
            'engine' => 'docling_tesseract',
            'languages' => self::OCR_LANGUAGES,
        ]);

        return [
            'queue' => self::QUEUE_HEAVY_OCR,
            'sla_ms' => null,
            'ocr_slot_token' => $slotToken,
            'languages' => self::OCR_LANGUAGES,
        ];
    }
}
