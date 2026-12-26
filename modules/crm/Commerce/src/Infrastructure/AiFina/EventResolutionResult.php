<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\AiFina;

/**
 * Immutable outcome of parsing and reconciling a `core.finance.document_ready.v1` event
 * (full `FinanceDocumentReadyV1` or short `CommercialDocumentPostedEvent`) against an authoritative
 * Commerce snapshot (`C44b`, `Z287`, `Z288`).
 */
final readonly class EventResolutionResult
{
    public const string FORMAT_FULL_V1 = 'full_finance_document_ready_v1';
    public const string FORMAT_SHORT_V1 = 'short_commercial_document_posted_v1';

    public const string ACTION_START_ATTEMPT = 'start_attempt';
    public const string ACTION_RECONCILE_ONLY = 'reconcile_only';

    public function __construct(
        public string $format,
        public string $action,
        public ResolvedDraftBasis $resolvedBasis,
        public string $eventId,
        public bool $replayedAttempt,
        public bool $shouldReserveOperation,
    ) {}
}
