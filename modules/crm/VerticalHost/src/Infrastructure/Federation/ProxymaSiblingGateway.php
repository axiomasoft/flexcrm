<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\VerticalHost\Domain\Events\ExternalSessionRevokedV1;
use FlexCrm\Modules\VerticalHost\Presentation\SduiPayloadSanitizer;
use Illuminate\Database\ConnectionInterface;
use SensitiveParameter;

/**
 * Governed egress gateway for 1st-party sibling `iFina` (`Proxyma` route `aifina_mtls_sibling`,
 * `auth_strategy = mtls_hmac_proxyma`, `pii_policy = certified_ru_processor_dpa`).
 *
 * Invariants:
 * - Zero direct SQL connections to `iFina`'s database (`ADR-N24`).
 * - `S04`: strictly forbids executing remote HTTP/mTLS I/O inside an open PostgreSQL transaction.
 * - `S03`: enforces decreasing monotonic `WireDeadlineBudget` (`timeout_ms <= 1500` for SDUI, `<= 10000` for sync/MCP).
 * - `S02`: canonicalizes outbound JSON under RFC 8785 JCS (`zeroFloat = true`) and signs Standard Webhooks 1.0 headers.
 */
final readonly class ProxymaSiblingGateway
{
    public const string ENDPOINT_PROFILE = 'aifina_mtls_sibling';
    public const string AUTH_STRATEGY = 'mtls_hmac_proxyma';
    public const string PII_POLICY = 'certified_ru_processor_dpa';
    public const int SDUI_MAX_TIMEOUT_MS = 1500;
    public const int DEFAULT_MAX_TIMEOUT_MS = 10000;

    /**
     * @param Closure(array<string, mixed>): array<string, mixed> $transport `(array $request): array $response`
     */
    public function __construct(
        private Closure $transport,
        #[SensitiveParameter]
        private string $webhookSigningSecret,
        private ?ConnectionInterface $db = null,
        private ?SduiPayloadSanitizer $sduiSanitizer = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /**
     * Delivers Standard Webhooks 1.0 `flexcrm.sibling.session_revoked.v1` over `Proxyma` mTLS.
     *
     * @return array{delivery_id: string, delivered: bool, headers: array<string, string>, canonical_body: string}
     */
    #[\NoDiscard]
    public function deliverSessionRevokedWebhook(
        ExternalSessionRevokedV1 $event,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
        int $unixTimestamp,
    ): array {
        $this->assertOutsideDatabaseTransaction('deliverSessionRevokedWebhook');
        $timeoutMs = $this->computeBoundedTimeoutMs($deadlineMonotonicNs, $nowMonotonicNs, 200, self::DEFAULT_MAX_TIMEOUT_MS);

        $webhookId = 'msg_'.$event->eventId;
        $canonicalBody = $this->canonicalizer->canonicalizeValue($event->toWebhookPayload(), true);
        $signedContent = sprintf('%s.%d.%s', $webhookId, $unixTimestamp, $canonicalBody);
        $signature = 'v1,'.base64_encode(hash_hmac('sha256', $signedContent, $this->webhookSigningSecret, true));

        $headers = [
            'Content-Type' => 'application/json',
            'X-Proxyma-Profile' => self::ENDPOINT_PROFILE,
            'X-Proxyma-Auth-Strategy' => self::AUTH_STRATEGY,
            'X-Proxyma-Pii-Policy' => self::PII_POLICY,
            'webhook-id' => $webhookId,
            'webhook-timestamp' => (string) $unixTimestamp,
            'webhook-signature' => $signature,
        ];

        $response = ($this->transport)([
            'method' => 'POST',
            'path' => '/federated/v1/webhooks/session-revoked',
            'headers' => $headers,
            'body' => $canonicalBody,
            'timeout_ms' => $timeoutMs,
        ]);

        $status = (int) ($response['status'] ?? 200);

        return [
            'delivery_id' => $webhookId,
            'delivered' => $status >= 200 && $status < 300,
            'headers' => $headers,
            'canonical_body' => $canonicalBody,
        ];
    }

    /**
     * Pushes an S05/S06 sync intent with `FlexCrm-Operation-Id` + `fence_token` (`POST /federated/v1/documents/sync`).
     *
     * @param array<string, mixed> $payload
     * @return array{outcome: string, status: int, journal_entry_id: ?string, invoice_entity_id: ?string, doc_number: ?string, error_code: ?string}
     */
    #[\NoDiscard]
    public function pushSyncIntent(
        string $accountId,
        string $companyId,
        string $operationId,
        string $idempotencyKey,
        int $fenceToken,
        array $payload,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): array {
        $this->assertOutsideDatabaseTransaction('pushSyncIntent');
        $timeoutMs = $this->computeBoundedTimeoutMs($deadlineMonotonicNs, $nowMonotonicNs, 200, self::DEFAULT_MAX_TIMEOUT_MS);

        $canonicalBody = $this->canonicalizer->canonicalizeValue($payload, true);
        $headers = [
            'Content-Type' => 'application/json',
            'X-Proxyma-Profile' => self::ENDPOINT_PROFILE,
            'X-Proxyma-Pii-Policy' => self::PII_POLICY,
            'FlexCrm-Account-Id' => $accountId,
            'FlexCrm-Company-Id' => $companyId,
            'FlexCrm-Operation-Id' => $operationId,
            'FlexCrm-Idempotency-Key' => $idempotencyKey,
            'FlexCrm-Fence-Token' => (string) $fenceToken,
        ];

        $response = ($this->transport)([
            'method' => 'POST',
            'path' => '/federated/v1/documents/sync',
            'headers' => $headers,
            'body' => $canonicalBody,
            'timeout_ms' => $timeoutMs,
        ]);

        if (($response['timed_out'] ?? false) === true) {
            return [
                'outcome' => 'uncertain_timeout',
                'status' => 504,
                'journal_entry_id' => null,
                'invoice_entity_id' => null,
                'doc_number' => null,
                'error_code' => 'proxyma.upstream_timeout',
            ];
        }

        $status = (int) ($response['status'] ?? 500);
        if ($status === 502 || $status === 503 || $status === 504 || $status === 0) {
            return [
                'outcome' => 'uncertain_timeout',
                'status' => $status,
                'journal_entry_id' => null,
                'invoice_entity_id' => null,
                'doc_number' => null,
                'error_code' => 'proxyma.transport_ambiguous',
            ];
        }

        $body = is_array($response['body'] ?? null) ? $response['body'] : [];
        if ($status >= 200 && $status < 300) {
            $journalEntryId = isset($body['journal_entry_id']) && is_string($body['journal_entry_id'])
                ? $body['journal_entry_id']
                : null;
            $invoiceId = isset($body['invoice_entity_id']) && is_string($body['invoice_entity_id'])
                ? $body['invoice_entity_id']
                : null;
            $docNumber = isset($body['doc_number']) && is_string($body['doc_number'])
                ? $body['doc_number']
                : null;

            return [
                'outcome' => $journalEntryId !== null ? 'posted_confirmed' : 'delivered_awaiting_posting',
                'status' => $status,
                'journal_entry_id' => $journalEntryId,
                'invoice_entity_id' => $invoiceId,
                'doc_number' => $docNumber,
                'error_code' => null,
            ];
        }

        return [
            'outcome' => 'rejected',
            'status' => $status,
            'journal_entry_id' => null,
            'invoice_entity_id' => null,
            'doc_number' => null,
            'error_code' => isset($body['error_code']) && is_string($body['error_code']) ? $body['error_code'] : 'aifina.sync_rejected',
        ];
    }

    /**
     * Reconciles an `uncertain` operation by `operation_id` (`GET /federated/v1/operations/{operation_id}`, `S05/S06`)
     * BEFORE ever attempting a retry `POST`.
     *
     * @return array{state: string, journal_entry_id: ?string, invoice_entity_id: ?string, doc_number: ?string}
     */
    #[\NoDiscard]
    public function reconcileOperation(
        string $accountId,
        string $companyId,
        string $operationId,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): array {
        $this->assertOutsideDatabaseTransaction('reconcileOperation');
        $timeoutMs = $this->computeBoundedTimeoutMs($deadlineMonotonicNs, $nowMonotonicNs, 150, self::DEFAULT_MAX_TIMEOUT_MS);

        $response = ($this->transport)([
            'method' => 'GET',
            'path' => '/federated/v1/operations/'.rawurlencode($operationId),
            'headers' => [
                'Accept' => 'application/json',
                'X-Proxyma-Profile' => self::ENDPOINT_PROFILE,
                'FlexCrm-Account-Id' => $accountId,
                'FlexCrm-Company-Id' => $companyId,
                'FlexCrm-Operation-Id' => $operationId,
            ],
            'body' => null,
            'timeout_ms' => $timeoutMs,
        ]);

        $status = (int) ($response['status'] ?? 500);
        $body = is_array($response['body'] ?? null) ? $response['body'] : [];

        if ($status === 404) {
            return [
                'state' => 'absent_confirmed',
                'journal_entry_id' => null,
                'invoice_entity_id' => null,
                'doc_number' => null,
            ];
        }

        if ($status === 200 && isset($body['journal_entry_id']) && is_string($body['journal_entry_id'])) {
            return [
                'state' => 'posted_confirmed',
                'journal_entry_id' => $body['journal_entry_id'],
                'invoice_entity_id' => isset($body['invoice_entity_id']) && is_string($body['invoice_entity_id'])
                    ? $body['invoice_entity_id']
                    : null,
                'doc_number' => isset($body['doc_number']) && is_string($body['doc_number'])
                    ? $body['doc_number']
                    : null,
            ];
        }

        return [
            'state' => 'still_uncertain',
            'journal_entry_id' => null,
            'invoice_entity_id' => null,
            'doc_number' => null,
        ];
    }

    /**
     * Fetches daily Control Totals from `iFina` (`GET /federated/v1/control-totals`).
     *
     * @return array{
     *   operation_count: int,
     *   net_minor: int,
     *   vat_minor: int,
     *   gross_minor: int,
     *   operation_ids: list<string>
     * }
     */
    #[\NoDiscard]
    public function fetchControlTotals(
        string $accountId,
        string $companyId,
        string $accountingAccountCode,
        string $periodStart,
        string $periodEnd,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): array {
        $this->assertOutsideDatabaseTransaction('fetchControlTotals');
        $timeoutMs = $this->computeBoundedTimeoutMs($deadlineMonotonicNs, $nowMonotonicNs, 200, self::DEFAULT_MAX_TIMEOUT_MS);

        $query = http_build_query([
            'account_code' => $accountingAccountCode,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
        ]);

        $response = ($this->transport)([
            'method' => 'GET',
            'path' => '/federated/v1/control-totals?'.$query,
            'headers' => [
                'Accept' => 'application/json',
                'X-Proxyma-Profile' => self::ENDPOINT_PROFILE,
                'FlexCrm-Account-Id' => $accountId,
                'FlexCrm-Company-Id' => $companyId,
            ],
            'body' => null,
            'timeout_ms' => $timeoutMs,
        ]);

        $body = is_array($response['body'] ?? null) ? $response['body'] : [];
        $opIds = [];
        if (is_array($body['operation_ids'] ?? null)) {
            foreach ($body['operation_ids'] as $opId) {
                if (is_string($opId) && $opId !== '') {
                    $opIds[] = $opId;
                }
            }
        }

        return [
            'operation_count' => (int) ($body['operation_count'] ?? 0),
            'net_minor' => (int) ($body['net_minor'] ?? 0),
            'vat_minor' => (int) ($body['vat_minor'] ?? 0),
            'gross_minor' => (int) ($body['gross_minor'] ?? 0),
            'operation_ids' => $opIds,
        ];
    }

    /**
     * Fetches and server-side sanitizes the declarative SDUI payload for `aifina_counterparty_balance_widget`
     * (`timeout_ms <= 1500` + `SduiPayloadSanitizer`).
     */
    #[\NoDiscard]
    public function fetchCounterpartyBalanceSdui(
        string $accountId,
        string $companyId,
        string $counterpartyCompanyRef,
        ?ResolvedFieldPolicy $fieldPolicy,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): string {
        $this->assertOutsideDatabaseTransaction('fetchCounterpartyBalanceSdui');
        $timeoutMs = $this->computeBoundedTimeoutMs($deadlineMonotonicNs, $nowMonotonicNs, 100, self::SDUI_MAX_TIMEOUT_MS);

        $response = ($this->transport)([
            'method' => 'POST',
            'path' => '/federated/v1/sdui/counterparty-balance',
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Proxyma-Profile' => self::ENDPOINT_PROFILE,
                'FlexCrm-Account-Id' => $accountId,
                'FlexCrm-Company-Id' => $companyId,
            ],
            'body' => $this->canonicalizer->canonicalizeValue([
                'counterparty_company_ref' => $counterpartyCompanyRef,
            ], true),
            'timeout_ms' => $timeoutMs,
        ]);

        /** @var array<string, mixed>|string $rawPayload */
        $rawPayload = is_array($response['body'] ?? null) || is_string($response['body'] ?? null)
            ? $response['body']
            : [];

        if ($this->sduiSanitizer !== null) {
            return $this->sduiSanitizer->sanitize($rawPayload, $fieldPolicy);
        }

        return is_string($rawPayload)
            ? $this->canonicalizer->canonicalize($rawPayload, true)
            : $this->canonicalizer->canonicalizeValue($rawPayload, true);
    }

    private function assertOutsideDatabaseTransaction(string $method): void
    {
        if ($this->db !== null && $this->db->transactionLevel() > 0) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'vertical_host.external_io_inside_tx_forbidden',
                detail: sprintf('S04 violation: ProxymaSiblingGateway::%s() must never run inside an open DB transaction.', $method),
                httpStatusOverride: 500,
            );
        }
    }

    private function computeBoundedTimeoutMs(
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
        int $minRequiredMs,
        int $maxAllowedMs,
    ): int {
        $remainingNs = $deadlineMonotonicNs - $nowMonotonicNs;
        $remainingMs = $remainingNs <= 0 ? 0 : intdiv($remainingNs, 1_000_000);
        if ($remainingMs < $minRequiredMs) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf('Monotonic WireDeadlineBudget (%dms) is below minimum %dms (S03).', $remainingMs, $minRequiredMs),
                httpStatusOverride: 504,
            );
        }

        return min($remainingMs, $maxAllowedMs);
    }
}
