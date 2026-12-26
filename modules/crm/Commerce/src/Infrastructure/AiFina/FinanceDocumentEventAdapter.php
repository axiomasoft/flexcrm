<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\AiFina;

use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;

/**
 * Dual-format reader for `core.finance.document_ready.v1` (`C44b`, `Z287`, `Z288`, `S02`, `S11`):
 * - Strictly distinguishes full `FinanceDocumentReadyV1` vs short `CommercialDocumentPostedEvent`.
 * - Rejects `commerce.invoice.issued.v1`, untrusted producers, malformed/incomplete payloads,
 *   null/ambiguous `dealId`, `UPD_503`, and tampered totals/digests.
 * - Never guesses missing revisions or synthesizes missing lines; always resolves against the
 *   exact immutable Commerce snapshot via `AuthoritativeInvoiceSnapshotSource`.
 * - Enforces leader mode (`command` vs `event` with explicit delegation) and `eventId`-independent
 *   identity (`B`, `k_r`, `h_r`).
 */
final readonly class FinanceDocumentEventAdapter
{
    private const string UUID_V7_PATTERN = AuthoritativeInvoiceSnapshot::UUID_V7_PATTERN;
    private const string UUID_V7_CORE = '[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
    private const string TRUSTED_PRODUCER_CELL = 'crm';
    private const string FINANCE_EVENT_TYPE = FinanceDocumentReadyV1::EVENT_TYPE;

    public function __construct(
        private AuthoritativeInvoiceSnapshotSource $snapshotSource,
        private CommerceDraftBasisResolver $basisResolver = new CommerceDraftBasisResolver(),
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /**
     * Resolves an incoming outbox envelope into an authoritative v2 draft basis outcome.
     *
     * @param ?string $existingAttemptKey Optional already-started attempt key (`k_r`) for idempotent replay detection.
     */
    #[\NoDiscard]
    public function resolveFromEnvelope(
        EventEnvelope $envelope,
        string $accountId,
        string $companyId,
        string $installationId,
        string $environment,
        string $tenantOrgId,
        string $externalSystem,
        string $settlementPartId,
        string $operationId,
        ?string $expectedDealId = null,
        ?string $existingAttemptKey = null,
        string $targetKind = 'commercial_invoice_draft',
    ): EventResolutionResult {
        // 1. Envelope trust & scope checks (fail closed)
        if ($envelope->producerCell !== self::TRUSTED_PRODUCER_CELL) {
            throw self::reject('commerce.untrusted_event_producer', sprintf('Untrusted event producerCell "%s".', $envelope->producerCell), 403);
        }

        if ($envelope->eventType !== self::FINANCE_EVENT_TYPE) {
            throw self::reject(
                'commerce.unsupported_event_type',
                sprintf('Event type "%s" is not accepted; expected "%s".', $envelope->eventType, self::FINANCE_EVENT_TYPE),
                422,
            );
        }

        if ($envelope->schemaVersion !== 1) {
            throw self::reject('commerce.unsupported_event_schema_version', sprintf('Unsupported schemaVersion %d.', $envelope->schemaVersion), 422);
        }

        if (! hash_equals($accountId, $envelope->accountId) || $envelope->scopeId === null || ! hash_equals($companyId, $envelope->scopeId)) {
            throw self::reject('commerce.event_scope_mismatch', 'Event envelope account/company does not match active scope.', 403);
        }

        if (preg_match(AuthoritativeInvoiceSnapshot::SETTLEMENT_PART_PATTERN, $settlementPartId) !== 1) {
            throw self::reject('commerce.invalid_settlement_part', 'Explicit valid settlementPartId is required.', 422);
        }

        $payload = $envelope->payload;
        // S02: reject floats anywhere in payload
        $_ = $this->canonicalizer->canonicalizeValue($payload, true);

        // 2. Detect format strictly by schema markers (never guess!)
        $hasFullMarkers = array_key_exists('lines', $payload)
            || array_key_exists('source_entity_ref', $payload)
            || array_key_exists('document_jcs_sha256', $payload)
            || array_key_exists('document_revision', $payload);

        $hasShortMarkers = array_key_exists('document_id', $payload)
            && array_key_exists('document_number', $payload)
            && array_key_exists('shipment_tax_date', $payload)
            && array_key_exists('order_id', $payload);

        if ($hasFullMarkers && ! $hasShortMarkers) {
            return $this->resolveFullFormat(
                envelope: $envelope,
                payload: $payload,
                accountId: $accountId,
                companyId: $companyId,
                installationId: $installationId,
                environment: $environment,
                tenantOrgId: $tenantOrgId,
                externalSystem: $externalSystem,
                settlementPartId: $settlementPartId,
                operationId: $operationId,
                expectedDealId: $expectedDealId,
                existingAttemptKey: $existingAttemptKey,
                targetKind: $targetKind,
            );
        }

        if ($hasShortMarkers && ! $hasFullMarkers) {
            return $this->resolveShortFormat(
                envelope: $envelope,
                payload: $payload,
                accountId: $accountId,
                companyId: $companyId,
                installationId: $installationId,
                environment: $environment,
                tenantOrgId: $tenantOrgId,
                externalSystem: $externalSystem,
                settlementPartId: $settlementPartId,
                operationId: $operationId,
                expectedDealId: $expectedDealId,
                existingAttemptKey: $existingAttemptKey,
                targetKind: $targetKind,
            );
        }

        throw self::reject(
            'commerce.unknown_finance_event_format',
            'Event payload matches neither full FinanceDocumentReadyV1 nor short CommercialDocumentPostedEvent.',
            422,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function resolveFullFormat(
        EventEnvelope $envelope,
        array $payload,
        string $accountId,
        string $companyId,
        string $installationId,
        string $environment,
        string $tenantOrgId,
        string $externalSystem,
        string $settlementPartId,
        string $operationId,
        ?string $expectedDealId,
        ?string $existingAttemptKey,
        string $targetKind,
    ): EventResolutionResult {
        $requiredKeys = [
            'event_type',
            'schema_version',
            'emitter_scope_id',
            'source_entity_ref',
            'document_revision',
            'document_kind',
            'document_number',
            'document_date',
            'accounting_direction',
            'counterparty_inn',
            'currency',
            'total_net_minor',
            'total_vat_minor',
            'total_gross_minor',
            'lines',
            'related_entity_refs',
            'document_jcs_sha256',
        ];
        foreach ($requiredKeys as $key) {
            if (! array_key_exists($key, $payload)) {
                throw self::reject('commerce.incomplete_full_event', sprintf('Full FinanceDocumentReadyV1 payload missing required key "%s".', $key), 422);
            }
        }

        if ($payload['document_kind'] !== 'commercial_invoice') {
            throw self::reject(
                'commerce.unapproved_event_document_kind',
                sprintf('Unsupported full event document_kind "%s"; only "commercial_invoice" is allowed.', (string) $payload['document_kind']),
                422,
            );
        }

        if ($payload['accounting_direction'] !== 'receivable_sale') {
            throw self::reject('commerce.invalid_accounting_direction', 'Expected accounting_direction "receivable_sale".', 422);
        }

        $sourceEntityRef = $payload['source_entity_ref'];
        if (! is_string($sourceEntityRef) || preg_match('/\A(?:urn:flex:entity:)?commerce\.invoice:('.self::UUID_V7_CORE.')\z/', $sourceEntityRef, $m) !== 1) {
            throw self::reject('commerce.invalid_event_source_ref', 'Full event source_entity_ref must be commerce.invoice:<uuidv7>.', 422);
        }
        $sourceInvoiceId = $m[1];

        $revision = $payload['document_revision'];
        if (! is_int($revision) || $revision < 1 || $revision !== $envelope->revision) {
            throw self::reject('commerce.event_revision_mismatch', 'Full event document_revision must be >= 1 and match envelope revision.', 422);
        }

        $digest = $payload['document_jcs_sha256'];
        if (! is_string($digest) || preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1) {
            throw self::reject('commerce.invalid_event_digest', 'Full event document_jcs_sha256 must be lowercase 64-hex.', 422);
        }
        $unsigned = $payload;
        unset($unsigned['document_jcs_sha256']);
        $computedDigest = hash('sha256', $this->canonicalizer->canonicalizeValue($unsigned, true));
        if (! hash_equals($computedDigest, $digest)) {
            throw self::reject('commerce.event_digest_mismatch', 'Full event document_jcs_sha256 does not match canonical payload.', 422);
        }

        $lines = $payload['lines'];
        if (! is_array($lines) || $lines === [] || ! array_is_list($lines)) {
            throw self::reject('commerce.incomplete_full_event', 'Full event lines must be a non-empty list.', 422);
        }

        $netMinor = $this->requireInt($payload, 'total_net_minor');
        $vatMinor = $this->requireInt($payload, 'total_vat_minor');
        $grossMinor = $this->requireInt($payload, 'total_gross_minor');
        $sumNet = 0;
        $sumVat = 0;
        $sumGross = 0;
        foreach ($lines as $line) {
            if (! is_array($line)) {
                throw self::reject('commerce.incomplete_full_event', 'Each full event line must be an object.', 422);
            }
            $ln = $this->requireInt($line, 'net_minor');
            $lv = $this->requireInt($line, 'vat_minor');
            $lg = $this->requireInt($line, 'gross_minor');
            if ($lg !== $ln + $lv) {
                throw self::reject('commerce.event_totals_mismatch', 'Full event line gross !== net + vat.', 422);
            }
            $sumNet += $ln;
            $sumVat += $lv;
            $sumGross += $lg;
        }
        if ($grossMinor !== $netMinor + $vatMinor || $sumNet !== $netMinor || $sumVat !== $vatMinor || $sumGross !== $grossMinor) {
            throw self::reject('commerce.event_totals_mismatch', 'Full event document totals do not match line sums.', 422);
        }

        $relatedRefs = $payload['related_entity_refs'];
        if (! is_array($relatedRefs) || ! array_is_list($relatedRefs)) {
            throw self::reject('commerce.event_deal_ambiguous', 'Full event related_entity_refs must be a list.', 422);
        }
        $dealIds = [];
        foreach ($relatedRefs as $ref) {
            if (is_string($ref) && preg_match('/\A(?:urn:flex:entity:)?sales\.deal:('.self::UUID_V7_CORE.')\z/', $ref, $dm) === 1) {
                $dealIds[] = $dm[1];
            }
        }
        if (count($dealIds) !== 1) {
            throw self::reject('commerce.event_deal_ambiguous', 'Full event must reference exactly one sales.deal:<uuidv7>.', 422);
        }
        $eventDealId = $dealIds[0];
        if ($expectedDealId !== null && ! hash_equals($expectedDealId, $eventDealId)) {
            throw self::reject('commerce.event_deal_mismatch', 'Full event dealId does not match expected deal D.', 409);
        }

        $snapshot = $this->loadExactSnapshotOrFail($accountId, $companyId, $sourceInvoiceId, $settlementPartId, $revision);

        // Cross-check full event content against immutable Commerce snapshot
        if (
            ! hash_equals($snapshot->dealId ?? '', $eventDealId)
            || ! hash_equals($snapshot->sourceNumber, (string) $payload['document_number'])
            || ! hash_equals($snapshot->economicDate, (string) $payload['document_date'])
            || ! hash_equals($snapshot->currency, (string) $payload['currency'])
            || ! hash_equals($snapshot->counterpartyInn, (string) $payload['counterparty_inn'])
            || ($payload['counterparty_kpp'] ?? null) !== $snapshot->counterpartyKpp
            || $snapshot->totalNetMinor !== $netMinor
            || $snapshot->totalVatMinor !== $vatMinor
            || $snapshot->totalGrossMinor !== $grossMinor
            || count($snapshot->lines) !== count($lines)
        ) {
            throw self::reject('commerce.event_snapshot_mismatch', 'Full event fields do not match authoritative Commerce snapshot.', 409);
        }

        foreach ($snapshot->lines as $idx => $snapLine) {
            /** @var array<string, mixed> $evLine */
            $evLine = $lines[$idx];
            if (
                $this->requireInt($evLine, 'line_no') !== $snapLine->lineNo
                || (string) ($evLine['item_code'] ?? '') !== $snapLine->itemCode
                || (string) ($evLine['quantity_fixed6'] ?? '') !== $snapLine->quantityFixed6
                || $this->requireInt($evLine, 'unit_price_net_minor') !== $snapLine->unitPriceNetMinor
                || $this->requireInt($evLine, 'net_minor') !== $snapLine->netMinor
                || $this->requireInt($evLine, 'vat_minor') !== $snapLine->vatMinor
                || $this->requireInt($evLine, 'gross_minor') !== $snapLine->grossMinor
            ) {
                throw self::reject('commerce.event_snapshot_mismatch', sprintf('Full event line %d does not match authoritative Commerce snapshot.', $snapLine->lineNo), 409);
            }
        }

        return $this->finalizeOutcome(
            format: EventResolutionResult::FORMAT_FULL_V1,
            envelope: $envelope,
            snapshot: $snapshot,
            accountId: $accountId,
            companyId: $companyId,
            dealId: $eventDealId,
            installationId: $installationId,
            environment: $environment,
            tenantOrgId: $tenantOrgId,
            externalSystem: $externalSystem,
            sourceInvoiceId: $sourceInvoiceId,
            settlementPartId: $settlementPartId,
            requestedRevision: $revision,
            operationId: $operationId,
            existingAttemptKey: $existingAttemptKey,
            targetKind: $targetKind,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function resolveShortFormat(
        EventEnvelope $envelope,
        array $payload,
        string $accountId,
        string $companyId,
        string $installationId,
        string $environment,
        string $tenantOrgId,
        string $externalSystem,
        string $settlementPartId,
        string $operationId,
        ?string $expectedDealId,
        ?string $existingAttemptKey,
        string $targetKind,
    ): EventResolutionResult {
        $requiredKeys = [
            'account_id',
            'company_id',
            'document_kind',
            'document_id',
            'document_number',
            'order_id',
            'deal_id',
            'shipment_tax_date',
            'total_net_minor',
            'total_vat_minor',
            'total_gross_minor',
            'currency',
        ];
        foreach ($requiredKeys as $key) {
            if (! array_key_exists($key, $payload)) {
                throw self::reject('commerce.incomplete_short_event', sprintf('Short CommercialDocumentPostedEvent missing required key "%s".', $key), 422);
            }
        }

        if ($payload['document_kind'] !== 'invoice') {
            throw self::reject(
                'commerce.unapproved_event_document_kind',
                sprintf('Unsupported short event document_kind "%s"; only "invoice" is allowed.', (string) $payload['document_kind']),
                422,
            );
        }

        $sourceInvoiceId = $payload['document_id'];
        if (! is_string($sourceInvoiceId) || preg_match(self::UUID_V7_PATTERN, $sourceInvoiceId) !== 1) {
            throw self::reject('commerce.invalid_event_source_ref', 'Short event document_id must be a valid UUIDv7.', 422);
        }

        $eventDealId = $payload['deal_id'];
        if (! is_string($eventDealId) || preg_match(self::UUID_V7_PATTERN, $eventDealId) !== 1) {
            throw self::reject('commerce.event_deal_missing', 'Short event deal_id is null or invalid; isolate until Commerce reconciliation.', 422);
        }
        if ($expectedDealId !== null && ! hash_equals($expectedDealId, $eventDealId)) {
            throw self::reject('commerce.event_deal_mismatch', 'Short event deal_id does not match expected deal D.', 409);
        }

        if (! is_string($payload['account_id']) || ! hash_equals($accountId, $payload['account_id'])
            || ! is_string($payload['company_id']) || ! hash_equals($companyId, $payload['company_id'])) {
            throw self::reject('commerce.event_scope_mismatch', 'Short event account_id/company_id does not match active scope.', 403);
        }

        $netMinor = $this->requireInt($payload, 'total_net_minor');
        $vatMinor = $this->requireInt($payload, 'total_vat_minor');
        $grossMinor = $this->requireInt($payload, 'total_gross_minor');
        if ($grossMinor !== $netMinor + $vatMinor) {
            throw self::reject('commerce.event_totals_mismatch', 'Short event gross !== net + vat.', 422);
        }

        $revision = $envelope->revision;
        if ($revision < 1) {
            throw self::reject('commerce.invalid_snapshot_revision', 'Short event envelope revision must be >= 1.', 422);
        }

        $snapshot = $this->loadExactSnapshotOrFail($accountId, $companyId, $sourceInvoiceId, $settlementPartId, $revision);

        if (
            ! hash_equals($snapshot->dealId ?? '', $eventDealId)
            || ! hash_equals($snapshot->sourceNumber, (string) $payload['document_number'])
            || ! hash_equals($snapshot->economicDate, (string) $payload['shipment_tax_date'])
            || ! hash_equals($snapshot->currency, (string) $payload['currency'])
            || $snapshot->totalNetMinor !== $netMinor
            || $snapshot->totalVatMinor !== $vatMinor
            || $snapshot->totalGrossMinor !== $grossMinor
        ) {
            throw self::reject('commerce.event_snapshot_mismatch', 'Short event totals/number/date/deal do not match authoritative Commerce snapshot.', 409);
        }

        return $this->finalizeOutcome(
            format: EventResolutionResult::FORMAT_SHORT_V1,
            envelope: $envelope,
            snapshot: $snapshot,
            accountId: $accountId,
            companyId: $companyId,
            dealId: $eventDealId,
            installationId: $installationId,
            environment: $environment,
            tenantOrgId: $tenantOrgId,
            externalSystem: $externalSystem,
            sourceInvoiceId: $sourceInvoiceId,
            settlementPartId: $settlementPartId,
            requestedRevision: $revision,
            operationId: $operationId,
            existingAttemptKey: $existingAttemptKey,
            targetKind: $targetKind,
        );
    }

    private function finalizeOutcome(
        string $format,
        EventEnvelope $envelope,
        AuthoritativeInvoiceSnapshot $snapshot,
        string $accountId,
        string $companyId,
        string $dealId,
        string $installationId,
        string $environment,
        string $tenantOrgId,
        string $externalSystem,
        string $sourceInvoiceId,
        string $settlementPartId,
        int $requestedRevision,
        string $operationId,
        ?string $existingAttemptKey,
        string $targetKind,
    ): EventResolutionResult {
        $resolved = $this->basisResolver->buildFromSnapshot(
            snapshot: $snapshot,
            accountId: $accountId,
            companyId: $companyId,
            dealId: $dealId,
            installationId: $installationId,
            environment: $environment,
            tenantOrgId: $tenantOrgId,
            externalSystem: $externalSystem,
            sourceInvoiceId: $sourceInvoiceId,
            settlementPartId: $settlementPartId,
            requestedRevision: $requestedRevision,
            operationId: $operationId,
            expectedLeaderMode: null,
            targetKind: $targetKind,
        );

        $replayed = $existingAttemptKey !== null && hash_equals($existingAttemptKey, $resolved->attemptKey);
        $isEventLeader = $resolved->leaderMode === 'event';

        return new EventResolutionResult(
            format: $format,
            action: $isEventLeader ? EventResolutionResult::ACTION_START_ATTEMPT : EventResolutionResult::ACTION_RECONCILE_ONLY,
            resolvedBasis: $resolved,
            eventId: $envelope->eventId,
            replayedAttempt: $replayed,
            shouldReserveOperation: $isEventLeader && ! $replayed,
        );
    }

    private function loadExactSnapshotOrFail(
        string $accountId,
        string $companyId,
        string $sourceInvoiceId,
        string $settlementPartId,
        int $revision,
    ): AuthoritativeInvoiceSnapshot {
        $snapshot = $this->snapshotSource->findExactRevision(
            accountId: $accountId,
            companyId: $companyId,
            sourceInvoiceId: $sourceInvoiceId,
            settlementPartId: $settlementPartId,
            revision: $revision,
        );

        if ($snapshot === null) {
            $available = $this->snapshotSource->listAvailableRevisions($accountId, $companyId, $sourceInvoiceId, $settlementPartId);
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.snapshot_revision_missing',
                detail: sprintf(
                    'Authoritative snapshot for invoice "%s" part "%s" revision %d is missing; guessing latest revision is forbidden.',
                    $sourceInvoiceId,
                    $settlementPartId,
                    $revision,
                ),
                context: [
                    'source_invoice_id' => $sourceInvoiceId,
                    'settlement_part_id' => $settlementPartId,
                    'requested_revision' => $revision,
                    'available_revisions' => $available,
                ],
                httpStatusOverride: 422,
            );
        }

        return $snapshot;
    }

    /**
     * @param array<string, mixed> $arr
     */
    private function requireInt(array $arr, string $key): int
    {
        if (! array_key_exists($key, $arr) || ! is_int($arr[$key])) {
            throw self::reject('commerce.invalid_event_numeric_field', sprintf('Field "%s" must be an integer.', $key), 422);
        }

        return $arr[$key];
    }

    private static function reject(string $code, string $detail, int $status): DomainProblem
    {
        return new DomainProblem(
            category: match ($status) {
                403 => ProblemCategory::Authorization,
                409 => ProblemCategory::Conflict,
                default => ProblemCategory::Validation,
            },
            errorCode: $code,
            detail: $detail,
            httpStatusOverride: $status,
        );
    }
}
