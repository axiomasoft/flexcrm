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
 * - `aifina.posting.confirmed.v1`: marks `aifina_sync_intents.delivery_state = 'posted_confirmed'`
 *   and upserts `aifina.posting_journal:<uuid>` in `integration.aifina_entity_links`.
 * - `aifina.payment.reconciled.v1`: updates `aifina.invoice:<uuid>` status (`partially_paid` / `paid`)
 *   and dispatches `stage_trigger: payment_received` for `Sales` deal automation.
 * - `aifina.reconciliation.discrepancy.v1`: flags `discrepancy_flagged` and spawns an accountant follow-up task.
 */
final readonly class AiFinaReconciliationConsumer
{
    public const string EVENT_POSTING_CONFIRMED = 'aifina.posting.confirmed.v1';
    public const string EVENT_PAYMENT_RECONCILED = 'aifina.payment.reconciled.v1';
    public const string EVENT_DISCREPANCY_DETECTED = 'aifina.reconciliation.discrepancy.v1';

    /**
     * @param ?Closure(array<string, mixed>): void $salesAutomationTrigger
     * @param ?Closure(array<string, mixed>): string $discrepancyTaskSpawner
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private ConnectionInterface $db,
        private ExternalEntityLinkRepository $entityLinks,
        #[SensitiveParameter]
        private string $webhookSigningSecret,
        private ?Closure $salesAutomationTrigger = null,
        private ?Closure $discrepancyTaskSpawner = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private ?Closure $clock = null,
    ) {}

    /**
     * Verifies Standard Webhooks 1.0 signature and processes an inbound `aifina.*.v1` event.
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

        $webhookId = $normalizedHeaders['webhook-id'] ?? '';
        $timestampStr = $normalizedHeaders['webhook-timestamp'] ?? '';
        $signatureHeader = $normalizedHeaders['webhook-signature'] ?? '';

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

        if (! is_array($payload)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.invalid_webhook_json',
                detail: 'Inbound iFina webhook payload must decode to a JSON object.',
            );
        }

        $expectedSig = 'v1,'.base64_encode(hash_hmac(
            'sha256',
            sprintf('%s.%d.%s', $webhookId, $timestamp, $canonicalBody),
            $this->webhookSigningSecret,
            true,
        ));

        if (! hash_equals($expectedSig, $signatureHeader)) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'aifina.webhook_signature_invalid',
                detail: 'Standard Webhooks 1.0 HMAC-SHA256 signature mismatch.',
                httpStatusOverride: 401,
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
            $updated = $this->db->affectingStatement(
                <<<'SQL'
                    UPDATE integration.aifina_sync_intents
                    SET delivery_state = 'posted_confirmed',
                        aifina_journal_entry_id = ?,
                        locked_until = NULL,
                        last_error_code = NULL,
                        updated_at = ?
                    WHERE account_id = ?
                      AND company_id = ?
                      AND operation_id = ?
                    SQL,
                [$journalEntryId, $nowIso, $accountId, $companyId, $operationId],
            );

            $resolvedLocalRef = $localEntityRef;
            if ($resolvedLocalRef === '') {
                $intentRows = $this->db->select(
                    'SELECT source_entity_ref FROM integration.aifina_sync_intents WHERE account_id = ? AND company_id = ? AND operation_id = ?',
                    [$accountId, $companyId, $operationId],
                );
                if ($intentRows !== []) {
                    $first = (array) $intentRows[0];
                    $resolvedLocalRef = (string) ($first['source_entity_ref'] ?? '');
                }
            }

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
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function handlePaymentReconciled(array $payload): array
    {
        $accountId = (string) ($payload['account_id'] ?? '');
        $companyId = (string) ($payload['company_id'] ?? '');
        $operationId = (string) ($payload['operation_id'] ?? UuidV7::generate());
        $invoiceEntityId = (string) ($payload['invoice_entity_id'] ?? '');
        $paymentStatus = (string) ($payload['payment_status'] ?? 'paid');
        if (! in_array($paymentStatus, ['partially_paid', 'paid'], true)) {
            $paymentStatus = 'paid';
        }
        $localEntityRef = (string) ($payload['local_entity_ref'] ?? '');
        $docNumber = (string) ($payload['doc_number'] ?? 'INV-'.$invoiceEntityId);
        $docDate = (string) ($payload['doc_date'] ?? $this->nowUtc()->format('Y-m-d'));
        $netMinor = (int) ($payload['total_net_minor'] ?? 0);
        $vatMinor = (int) ($payload['total_vat_minor'] ?? 0);
        $grossMinor = (int) ($payload['total_gross_minor'] ?? 0);
        $currency = (string) ($payload['currency'] ?? 'RUB');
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

        $this->db->affectingStatement(
            <<<'SQL'
                UPDATE integration.aifina_sync_intents
                SET delivery_state = 'discrepancy_flagged',
                    last_error_code = ?,
                    updated_at = ?
                WHERE account_id = ?
                  AND company_id = ?
                  AND operation_id = ?
                SQL,
            [$reasonCode, $nowIso, $accountId, $companyId, $operationId],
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
