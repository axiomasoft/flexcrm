<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\ExternalEntityLinkRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\ExternalEntityLink;
use Illuminate\Database\ConnectionInterface;
use JsonException;
use SensitiveParameter;

/**
 * Inbound Standard Webhooks 1.0 / Wire reconciliation consumer for `iFina` (`domains/08` §3.5):
 * - `aifina.posting.confirmed.v1`: marks sync intent `delivery_state = 'posted_confirmed'` via
 *   `integration.aifina_confirm_sync_intent_posting_v1` and upserts `aifina.posting_journal:<uuid>`.
 * - `aifina.payment.reconciled.v1`: updates `aifina.invoice:<uuid>` status (`partially_paid` / `paid`)
 *   and dispatches `stage_trigger: payment_received` for `Sales` deal automation.
 * - `aifina.reconciliation.discrepancy.v1`: flags `discrepancy_flagged` and spawns an accountant follow-up task.
 */
final readonly class AiFinaReconciliationConsumer
{
    public const string EVENT_POSTING_CONFIRMED = 'aifina.posting.confirmed.v1';
    public const string EVENT_PAYMENT_RECONCILED = 'aifina.payment.reconciled.v1';
    public const string EVENT_DISCREPANCY_DETECTED = 'aifina.reconciliation.discrepancy.v1';
    public const string EVENT_PAYMENT_SETTLED_SIGNAL = 'payment-settled';
    public const string EVENT_INVOICE_CREATED_SIGNAL = 'invoice-created';
    public const string ROLLBACK_FALLBACK = 'settlement.snapshot.v2';
    public const int REPLAY_FENCE_MIN_TTL_SECONDS = 86400;

    /**
     * @param Closure(string, string, int): bool $webhookReplayFence `(string $accountId, string $webhookId, int $ttlSeconds): bool` (returns true if newly claimed, false on replay)
     * @param ?Closure(array<string, mixed>): void $salesAutomationTrigger
     * @param ?Closure(array<string, mixed>): string $discrepancyTaskSpawner
     * @param ?Closure(): DateTimeImmutable $clock
     * @param bool $f3PilotProfile When true, treats payment/invoice signals strictly as read-refresh hints (zero link upsert, zero payment_received trigger, zero paid coercion)
     * @param ?Closure(array<string, mixed>): void $reconciliationRefreshRequester Optional authoritative read-refresh callback for known F3 scope
     * @param ?Closure(string, string, ?string): bool $knownScopeVerifier `(string $accountId, string $companyId, ?string $publisher): bool`
     */
    public function __construct(
        private ConnectionInterface $db,
        private ExternalEntityLinkRepository $entityLinks,
        #[SensitiveParameter]
        private string $webhookSigningSecret,
        private Closure $webhookReplayFence,
        private ?Closure $salesAutomationTrigger = null,
        private ?Closure $discrepancyTaskSpawner = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private ?Closure $clock = null,
        private bool $f3PilotProfile = false,
        private ?Closure $reconciliationRefreshRequester = null,
        private ?Closure $knownScopeVerifier = null,
        private ?string $expectedPublisher = null,
    ) {}

    /**
     * Verifies Standard Webhooks 1.0 signature over raw wire bytes (`${webhookId}.${timestamp}.${rawBody}`),
     * enforces strict RFC 8785 duplicate-key rejection (`S02`), atomically deduplicates `(account_id, webhook-id)`
     * (`S01`) BEFORE side effects, and processes the inbound `aifina.*.v1` event.
     *
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function consumeSignedWebhook(string $rawBody, array $headers, int $nowUnix, int $maxSkewSeconds = 300): array
    {
        $normalizedHeaders = [];
        foreach ($headers as $k => $v) {
            $normalizedHeaders[strtolower($k)] = $v;
        }

        $webhookId = trim($normalizedHeaders['webhook-id'] ?? '');
        $timestampStr = trim($normalizedHeaders['webhook-timestamp'] ?? '');
        $signatureHeader = trim($normalizedHeaders['webhook-signature'] ?? '');

        if ($webhookId === '' || $timestampStr === '' || $signatureHeader === '' || ! ctype_digit($timestampStr)) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'aifina.webhook_signature_missing',
                detail: 'Missing Standard Webhooks 1.0 headers (webhook-id, webhook-timestamp, webhook-signature).',
                httpStatusOverride: 401,
            );
        }

        $timestamp = (int) $timestampStr;
        if (abs($nowUnix - $timestamp) > $maxSkewSeconds) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'aifina.webhook_timestamp_skew',
                detail: 'Standard Webhooks 1.0 timestamp outside replay tolerance window.',
                httpStatusOverride: 401,
            );
        }

        // 1. Standard Webhooks 1.0: verify HMAC-SHA256 over exact raw wire body BEFORE canonicalizing!
        $expectedSig = 'v1,'.base64_encode(hash_hmac(
            'sha256',
            sprintf('%s.%d.%s', $webhookId, $timestamp, $rawBody),
            $this->webhookSigningSecret,
            true,
        ));

        $signatureMatched = false;
        $sigParts = preg_split('/\s+/', $signatureHeader);
        foreach ($sigParts === false ? [] : $sigParts as $candidateSig) {
            if ($candidateSig !== '' && hash_equals($expectedSig, $candidateSig)) {
                $signatureMatched = true;
            }
        }

        if (! $signatureMatched) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'aifina.webhook_signature_invalid',
                detail: 'Standard Webhooks 1.0 HMAC-SHA256 signature mismatch.',
                httpStatusOverride: 401,
            );
        }

        // 2. S02: canonicalize verified raw JSON to reject duplicate keys and floats before decoding.
        try {
            $canonicalBody = $this->canonicalizer->canonicalize($rawBody, true);
            /** @var mixed $payload */
            $payload = json_decode($canonicalBody, true, 64, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException|JsonException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.invalid_webhook_json',
                detail: 'Inbound iFina webhook failed strict RFC 8785 JSON validation: '.$e->getMessage(),
                previous: $e,
            );
        }

        if (! is_array($payload) || array_is_list($payload)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.invalid_webhook_json',
                detail: 'Inbound iFina webhook payload must decode to a JSON object.',
            );
        }

        $accountId = trim((string) ($payload['account_id'] ?? ''));
        if ($accountId === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.webhook_account_missing',
                detail: 'Inbound iFina webhook payload is missing required account_id.',
                httpStatusOverride: 422,
            );
        }

        // 3. S01: atomically claim `(account_id, webhook-id)` BEFORE invoking any DB or automation side effects!
        $replayTtlSeconds = max(self::REPLAY_FENCE_MIN_TTL_SECONDS, $maxSkewSeconds * 2);
        $newlyClaimed = ($this->webhookReplayFence)($accountId, $webhookId, $replayTtlSeconds);
        if (! $newlyClaimed) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'aifina.webhook_replayed',
                detail: sprintf('Inbound Standard Webhook "%s" has already been processed for account "%s" (S01 replay fence).', $webhookId, $accountId),
                context: ['account_id' => $accountId, 'webhook_id' => $webhookId],
                httpStatusOverride: 409,
            );
        }

        /** @var array<string, mixed> $payload */
        return $this->consumeVerifiedPayload($payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function consumeVerifiedPayload(array $payload): array
    {
        $eventType = (string) ($payload['event_type'] ?? '');

        if ($this->f3PilotProfile && in_array($eventType, [
            self::EVENT_PAYMENT_RECONCILED,
            self::EVENT_PAYMENT_SETTLED_SIGNAL,
            self::EVENT_INVOICE_CREATED_SIGNAL,
        ], true)) {
            return $this->handleF3RefreshSignalOnly($payload, $eventType);
        }

        return match ($eventType) {
            self::EVENT_POSTING_CONFIRMED => $this->handlePostingConfirmed($payload),
            self::EVENT_PAYMENT_RECONCILED => $this->handlePaymentReconciled($payload),
            self::EVENT_DISCREPANCY_DETECTED => $this->handleDiscrepancyDetected($payload),
            default => throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.unsupported_inbound_event',
                detail: sprintf('Unsupported inbound iFina event "%s".', $eventType),
            ),
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function handlePostingConfirmed(array $payload): array
    {
        $accountId = (string) ($payload['account_id'] ?? '');
        $companyId = (string) ($payload['company_id'] ?? '');
        $operationId = (string) ($payload['operation_id'] ?? '');
        $journalEntryId = (string) ($payload['journal_entry_id'] ?? '');
        $localEntityRef = (string) ($payload['local_entity_ref'] ?? '');
        $docNumber = (string) ($payload['doc_number'] ?? 'POST-'.$journalEntryId);
        $docDate = (string) ($payload['doc_date'] ?? $this->nowUtc()->format('Y-m-d'));
        $accountCode = (string) ($payload['accounting_account_code'] ?? '62.01');
        $netMinor = (int) ($payload['total_net_minor'] ?? 0);
        $vatMinor = (int) ($payload['total_vat_minor'] ?? 0);
        $grossMinor = (int) ($payload['total_gross_minor'] ?? 0);
        $currency = (string) ($payload['currency'] ?? 'RUB');
        $now = $this->nowUtc();
        $nowIso = $now->format('Y-m-d\TH:i:s.u\Z');

        return $this->db->transaction(function () use (
            $accountId,
            $companyId,
            $operationId,
            $journalEntryId,
            $localEntityRef,
            $docNumber,
            $docDate,
            $accountCode,
            $netMinor,
            $vatMinor,
            $grossMinor,
            $currency,
            $now,
            $nowIso,
            $payload,
        ): array {
            $confirmRows = $this->db->select(
                'SELECT * FROM integration.aifina_confirm_sync_intent_posting_v1(?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::timestamptz)',
                [$accountId, $companyId, $operationId, $journalEntryId, $nowIso],
            );
            $confirmFirst = $confirmRows !== [] ? (array) $confirmRows[0] : [];
            $updated = (int) ($confirmFirst['updated_count'] ?? 0);

            $resolvedLocalRef = $localEntityRef !== ''
                ? $localEntityRef
                : (string) ($confirmFirst['source_entity_ref'] ?? '');

            if ($resolvedLocalRef !== '' && $journalEntryId !== '') {
                $_saved = $this->entityLinks->upsert(new ExternalEntityLink(
                    id: UuidV7::generate(),
                    accountId: $accountId,
                    companyId: $companyId,
                    externalEntityType: 'aifina.posting_journal',
                    externalEntityId: $journalEntryId,
                    externalDocNumber: $docNumber,
                    externalDocDate: $docDate,
                    externalStatus: 'posted',
                    localEntityRef: $resolvedLocalRef,
                    linkRole: 'posting_result',
                    accountingAccountCode: $accountCode,
                    totalNetMinor: $netMinor,
                    totalVatMinor: $vatMinor,
                    totalGrossMinor: $grossMinor,
                    currency: $currency,
                    lastOperationId: $operationId,
                    lastSyncedAt: $now,
                ));

                $invoiceEntityId = isset($payload['invoice_entity_id']) && is_string($payload['invoice_entity_id'])
                    ? $payload['invoice_entity_id']
                    : null;
                if ($invoiceEntityId !== null && $invoiceEntityId !== '') {
                    $_inv = $this->entityLinks->upsert(new ExternalEntityLink(
                        id: UuidV7::generate(),
                        accountId: $accountId,
                        companyId: $companyId,
                        externalEntityType: 'aifina.invoice',
                        externalEntityId: $invoiceEntityId,
                        externalDocNumber: $docNumber,
                        externalDocDate: $docDate,
                        externalStatus: 'posted',
                        localEntityRef: $resolvedLocalRef,
                        linkRole: 'primary_source',
                        accountingAccountCode: $accountCode,
                        totalNetMinor: $netMinor,
                        totalVatMinor: $vatMinor,
                        totalGrossMinor: $grossMinor,
                        currency: $currency,
                        lastOperationId: $operationId,
                        lastSyncedAt: $now,
                    ));
                }
            }

            return [
                'event_type' => self::EVENT_POSTING_CONFIRMED,
                'operation_id' => $operationId,
                'journal_entry_id' => $journalEntryId,
                'intents_updated' => $updated,
                'delivery_state' => 'posted_confirmed',
            ];
        });
    }

    /**
     * F3 pilot profile signal handler (`C57a`, `Z297`, `Z300`).
     * Never coerces missing/unknown status to `paid`, never fabricates currency/totals/keys,
     * never upserts `aifina_entity_links`, and never fires `payment_received` automation.
     * For a known verified scope, requests an authoritative reconciliation re-read only.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function handleF3RefreshSignalOnly(array $payload, string $eventType): array
    {
        $accountId = isset($payload['account_id']) && is_string($payload['account_id']) ? trim($payload['account_id']) : '';
        $companyId = isset($payload['company_id']) && is_string($payload['company_id']) ? trim($payload['company_id']) : '';
        $publisher = isset($payload['publisher']) && is_string($payload['publisher']) ? trim($payload['publisher']) : null;
        $localEntityRef = isset($payload['local_entity_ref']) && is_string($payload['local_entity_ref']) ? trim($payload['local_entity_ref']) : '';
        $invoiceEntityId = isset($payload['invoice_entity_id']) && is_string($payload['invoice_entity_id']) ? trim($payload['invoice_entity_id']) : '';
        $currency = isset($payload['currency']) && is_string($payload['currency']) ? trim($payload['currency']) : '';
        $rawStatus = $payload['payment_status'] ?? null;
        $statusValid = is_string($rawStatus) && in_array($rawStatus, ['partially_paid', 'paid'], true);
        $incompleteSignal = ($invoiceEntityId === '' || $currency === '');
        $statusUnverified = ($eventType === self::EVENT_PAYMENT_RECONCILED && ! $statusValid);

        if ($this->expectedPublisher !== null && $publisher !== $this->expectedPublisher) {
            return $this->isolatedSignalResult($eventType, 'unknown_publisher', $incompleteSignal, $statusUnverified);
        }

        if ($accountId === '' || $companyId === '') {
            return $this->isolatedSignalResult($eventType, 'missing_scope', $incompleteSignal, $statusUnverified);
        }

        if ($this->knownScopeVerifier !== null && ! ($this->knownScopeVerifier)($accountId, $companyId, $publisher)) {
            return $this->isolatedSignalResult($eventType, 'foreign_or_unknown_scope', $incompleteSignal, $statusUnverified);
        }

        $refreshRequested = false;
        if ($this->reconciliationRefreshRequester !== null) {
            ($this->reconciliationRefreshRequester)([
                'event_type' => $eventType,
                'account_id' => $accountId,
                'company_id' => $companyId,
                'local_entity_ref' => $localEntityRef !== '' ? $localEntityRef : null,
                'invoice_entity_id' => $invoiceEntityId !== '' ? $invoiceEntityId : null,
                'source' => 'signal_refresh_only',
                'incomplete_signal' => $incompleteSignal,
                'status_unverified' => $statusUnverified,
            ]);
            $refreshRequested = true;
        }

        return [
            'event_type' => $eventType,
            'status' => $refreshRequested ? 'refresh_requested' : 'ignored_no_effects',
            'invoice_entity_id' => $invoiceEntityId !== '' ? $invoiceEntityId : null,
            'external_status' => null,
            'link_upserted' => false,
            'automation_triggered' => false,
            'reconciliation_requested' => $refreshRequested,
            'effects_count' => 0,
            'status_coerced_to_paid' => false,
            'incomplete_signal' => $incompleteSignal,
            'status_unverified' => $statusUnverified,
            'rollback_supported_to' => self::ROLLBACK_FALLBACK,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function isolatedSignalResult(
        string $eventType,
        string $reason,
        bool $incompleteSignal,
        bool $statusUnverified,
    ): array {
        return [
            'event_type' => $eventType,
            'status' => 'isolated',
            'reason' => $reason,
            'invoice_entity_id' => null,
            'external_status' => null,
            'link_upserted' => false,
            'automation_triggered' => false,
            'reconciliation_requested' => false,
            'effects_count' => 0,
            'status_coerced_to_paid' => false,
            'incomplete_signal' => $incompleteSignal,
            'status_unverified' => $statusUnverified,
            'rollback_supported_to' => self::ROLLBACK_FALLBACK,
        ];
    }

    /**
     * Legacy v1 subscription path outside the F3 pilot profile.
     * Never substitutes default `paid`, `RUB`, `0` totals, today's date, or synthetic operation IDs.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function handlePaymentReconciled(array $payload): array
    {
        $rawStatus = $payload['payment_status'] ?? null;
        if (! is_string($rawStatus) || ! in_array($rawStatus, ['partially_paid', 'paid'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.payment_status_invalid',
                detail: 'Inbound payment reconciliation event requires explicit payment_status ("partially_paid" or "paid"); default coercion to "paid" is forbidden.',
                context: [
                    'effects_count' => 0,
                    'rollback_supported_to' => self::ROLLBACK_FALLBACK,
                ],
                httpStatusOverride: 422,
            );
        }
        $paymentStatus = $rawStatus;

        $accountId = isset($payload['account_id']) && is_string($payload['account_id']) ? trim($payload['account_id']) : '';
        $companyId = isset($payload['company_id']) && is_string($payload['company_id']) ? trim($payload['company_id']) : '';
        $operationId = isset($payload['operation_id']) && is_string($payload['operation_id']) ? trim($payload['operation_id']) : '';
        $invoiceEntityId = isset($payload['invoice_entity_id']) && is_string($payload['invoice_entity_id']) ? trim($payload['invoice_entity_id']) : '';
        $localEntityRef = isset($payload['local_entity_ref']) && is_string($payload['local_entity_ref']) ? trim($payload['local_entity_ref']) : '';
        $docNumber = isset($payload['doc_number']) && is_string($payload['doc_number']) ? trim($payload['doc_number']) : '';
        $docDate = isset($payload['doc_date']) && is_string($payload['doc_date']) ? trim($payload['doc_date']) : '';
        $currency = isset($payload['currency']) && is_string($payload['currency']) ? trim($payload['currency']) : '';
        $hasAmounts = isset($payload['total_net_minor'], $payload['total_vat_minor'], $payload['total_gross_minor'])
            && is_int($payload['total_net_minor'])
            && is_int($payload['total_vat_minor'])
            && is_int($payload['total_gross_minor']);

        if (
            $accountId === ''
            || $companyId === ''
            || $operationId === ''
            || $invoiceEntityId === ''
            || $localEntityRef === ''
            || $docNumber === ''
            || $docDate === ''
            || $currency === ''
            || ! $hasAmounts
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.payment_payload_incomplete',
                detail: 'Inbound payment reconciliation event is missing required explicit fields (no default currency, date, sums, or synthetic operation ID permitted).',
                context: [
                    'effects_count' => 0,
                    'rollback_supported_to' => self::ROLLBACK_FALLBACK,
                ],
                httpStatusOverride: 422,
            );
        }

        $netMinor = $payload['total_net_minor'];
        $vatMinor = $payload['total_vat_minor'];
        $grossMinor = $payload['total_gross_minor'];
        $now = $this->nowUtc();

        $_updatedLink = $this->entityLinks->upsert(new ExternalEntityLink(
            id: UuidV7::generate(),
            accountId: $accountId,
            companyId: $companyId,
            externalEntityType: 'aifina.invoice',
            externalEntityId: $invoiceEntityId,
            externalDocNumber: $docNumber,
            externalDocDate: $docDate,
            externalStatus: $paymentStatus,
            localEntityRef: $localEntityRef,
            linkRole: 'primary_source',
            accountingAccountCode: '62.01',
            totalNetMinor: $netMinor,
            totalVatMinor: $vatMinor,
            totalGrossMinor: $grossMinor,
            currency: $currency,
            lastOperationId: $operationId,
            lastSyncedAt: $now,
        ));

        $automationDispatched = false;
        if ($paymentStatus === 'paid' && $this->salesAutomationTrigger !== null) {
            ($this->salesAutomationTrigger)([
                'stage_trigger' => 'payment_received',
                'account_id' => $accountId,
                'company_id' => $companyId,
                'local_entity_ref' => $localEntityRef,
                'external_entity_ref' => 'aifina.invoice:'.$invoiceEntityId,
                'paid_gross_minor' => $grossMinor,
                'currency' => $currency,
            ]);
            $automationDispatched = true;
        }

        return [
            'event_type' => self::EVENT_PAYMENT_RECONCILED,
            'invoice_entity_id' => $invoiceEntityId,
            'external_status' => $paymentStatus,
            'automation_triggered' => $automationDispatched,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function handleDiscrepancyDetected(array $payload): array
    {
        $accountId = (string) ($payload['account_id'] ?? '');
        $companyId = (string) ($payload['company_id'] ?? '');
        $operationId = (string) ($payload['operation_id'] ?? '');
        $reasonCode = (string) ($payload['reason_code'] ?? 'aifina.reconciliation_discrepancy');
        $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');

        $_ = $this->db->select(
            'SELECT * FROM integration.aifina_flag_sync_intent_discrepancy_v1(?::uuid, ?::uuid, ?::uuid, ?, ?::timestamptz)',
            [$accountId, $companyId, $operationId, $reasonCode, $nowIso],
        );

        $spawnedTaskId = null;
        if ($this->discrepancyTaskSpawner !== null) {
            $spawnedTaskId = ($this->discrepancyTaskSpawner)([
                'account_id' => $accountId,
                'company_id' => $companyId,
                'operation_id' => $operationId,
                'reason_code' => $reasonCode,
                'diff_gross_minor' => (int) ($payload['diff_gross_minor'] ?? 0),
            ]);
        }

        return [
            'event_type' => self::EVENT_DISCREPANCY_DETECTED,
            'operation_id' => $operationId,
            'delivery_state' => 'discrepancy_flagged',
            'discrepancy_task_id' => $spawnedTaskId,
        ];
    }

    private function nowUtc(): DateTimeImmutable
    {
        if ($this->clock !== null) {
            return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
