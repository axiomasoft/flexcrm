<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\VerticalHost\Domain\Events\ExternalSessionRevokedV1;
use FlexCrm\Modules\VerticalHost\Presentation\SduiPayloadSanitizer;
use Illuminate\Database\ConnectionInterface;
use JsonException;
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
    public const string SDUI_PLACEMENT_CODE = 'aifina_counterparty_balance_widget';
    public const string SDUI_REQUIRED_CAPABILITY = 'aifina.ledger.read';
    /** @var list<string> */
    public const array SDUI_ALLOWED_SCHEMA_VERSIONS = ['1.0', '2.0', 'aifina.ui/v2'];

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
        private ?ScopedDatabasePort $scopedDatabase = null,
    ) {}

    /**
     * Delivers Standard Webhooks 1.0 `flexcrm.sibling.session_revoked.v1` over `Proxyma` mTLS
     * and parses optional receiver confirmation (`applied`, `status`, `duplicate`, counts).
     *
     * @return array{
     *   delivery_id: string,
     *   delivered: bool,
     *   status_code: int,
     *   applied: bool,
     *   duplicate: bool,
     *   receipt_status: ?string,
     *   receipt_event_id: ?string,
     *   affected_grants: ?int,
     *   preserved_newer_grants: ?int,
     *   headers: array<string, string>,
     *   canonical_body: string
     * }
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
        $delivered = $status >= 200 && $status < 300;
        $receipt = $this->parseRevocationReceipt($response, $delivered);

        return [
            'delivery_id' => $webhookId,
            'delivered' => $delivered,
            'status_code' => $status,
            'applied' => $receipt['applied'],
            'duplicate' => $receipt['duplicate'],
            'receipt_status' => $receipt['receipt_status'],
            'receipt_event_id' => $receipt['receipt_event_id'],
            'affected_grants' => $receipt['affected_grants'],
            'preserved_newer_grants' => $receipt['preserved_newer_grants'],
            'headers' => $headers,
            'canonical_body' => $canonicalBody,
        ];
    }

    /**
     * Re-reads the receiver's stored revocation receipt after a lost or unconfirmed delivery response (`C36b`, `C36d`).
     *
     * @return array{
     *   delivery_id: string,
     *   delivered: bool,
     *   status_code: int,
     *   applied: bool,
     *   duplicate: bool,
     *   receipt_status: ?string,
     *   receipt_event_id: ?string,
     *   affected_grants: ?int,
     *   preserved_newer_grants: ?int
     * }
     */
    #[\NoDiscard]
    public function readSessionRevokedReceipt(
        string $eventId,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
        int $unixTimestamp,
    ): array {
        $this->assertOutsideDatabaseTransaction('readSessionRevokedReceipt');
        $timeoutMs = $this->computeBoundedTimeoutMs($deadlineMonotonicNs, $nowMonotonicNs, 200, self::DEFAULT_MAX_TIMEOUT_MS);

        $webhookId = 'msg_'.$eventId;
        $signedContent = sprintf('%s.%d.', $webhookId, $unixTimestamp);
        $signature = 'v1,'.base64_encode(hash_hmac('sha256', $signedContent, $this->webhookSigningSecret, true));

        $headers = [
            'X-Proxyma-Profile' => self::ENDPOINT_PROFILE,
            'X-Proxyma-Auth-Strategy' => self::AUTH_STRATEGY,
            'X-Proxyma-Pii-Policy' => self::PII_POLICY,
            'webhook-id' => $webhookId,
            'webhook-timestamp' => (string) $unixTimestamp,
            'webhook-signature' => $signature,
        ];

        $response = ($this->transport)([
            'method' => 'GET',
            'path' => '/federated/v1/webhooks/session-revoked/'.$eventId,
            'headers' => $headers,
            'body' => '',
            'timeout_ms' => $timeoutMs,
        ]);

        $status = (int) ($response['status'] ?? 404);
        $ok = $status >= 200 && $status < 300;
        $receipt = $this->parseRevocationReceipt($response, $ok);

        return [
            'delivery_id' => $webhookId,
            'delivered' => $ok,
            'status_code' => $status,
            'applied' => $receipt['applied'],
            'duplicate' => $receipt['duplicate'],
            'receipt_status' => $receipt['receipt_status'],
            'receipt_event_id' => $receipt['receipt_event_id'],
            'affected_grants' => $receipt['affected_grants'],
            'preserved_newer_grants' => $receipt['preserved_newer_grants'],
        ];
    }

    /**
     * @param array<string, mixed> $response
     * @return array{applied: bool, duplicate: bool, receipt_status: ?string, receipt_event_id: ?string, affected_grants: ?int, preserved_newer_grants: ?int}
     */
    private function parseRevocationReceipt(array $response, bool $httpOk): array
    {
        $empty = [
            'applied' => false,
            'duplicate' => false,
            'receipt_status' => null,
            'receipt_event_id' => null,
            'affected_grants' => null,
            'preserved_newer_grants' => null,
        ];
        if (! $httpOk) {
            return $empty;
        }
        $body = $response['body'] ?? null;
        if (is_string($body) && trim($body) !== '') {
            $decoded = json_decode($body, true);
            $body = is_array($decoded) ? $decoded : null;
        }
        if (! is_array($body)) {
            return $empty;
        }
        $applied = ($body['applied'] ?? false) === true;
        $receiptStatus = isset($body['status']) && is_string($body['status']) ? $body['status'] : null;
        $receiptEventId = isset($body['event_id']) && is_string($body['event_id']) ? $body['event_id'] : null;
        $duplicate = ($body['duplicate'] ?? false) === true;
        $affected = isset($body['affected_grants']) && is_int($body['affected_grants']) ? $body['affected_grants'] : null;
        $preserved = isset($body['preserved_newer_grants']) && is_int($body['preserved_newer_grants']) ? $body['preserved_newer_grants'] : null;

        return [
            'applied' => $applied,
            'duplicate' => $duplicate,
            'receipt_status' => $receiptStatus,
            'receipt_event_id' => $receiptEventId,
            'affected_grants' => $affected,
            'preserved_newer_grants' => $preserved,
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
     * (`timeout_ms <= 1500` + `SduiPayloadSanitizer` + schema/link/revocation guards, `C66b`, `Z306`, `Z311`).
     *
     * @param ?Closure(string, string, string, string): array{allowed: bool, permissions_version?: string, reason_code?: string} $authorizationGuard
     *        Invoked both before sending and after receiving the response to enforce placement, `aifina.ledger.read`,
     *        company/role scope, and mid-flight revocation (`403`, `effects_created=0`).
     * @param ?Closure(): int $monotonicClockNs Optional monotonic nanosecond clock for deterministic elapsed enforcement.
     * @param ?list<string> $allowedDataFields Optional explicit allowlist of keys preserved inside top-level `data`.
     */
    #[\NoDiscard]
    public function fetchCounterpartyBalanceSdui(
        string $accountId,
        string $companyId,
        string $counterpartyCompanyRef,
        ?ResolvedFieldPolicy $fieldPolicy,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
        ?string $asOfDate = null,
        ?string $permissionsVersion = null,
        ?Closure $authorizationGuard = null,
        ?string $returnEntityRef = null,
        ?Closure $monotonicClockNs = null,
        bool $requireKnownSchemaVersion = false,
        ?array $allowedDataFields = null,
    ): string {
        $this->assertOutsideDatabaseTransaction('fetchCounterpartyBalanceSdui');

        $effectivePermVersion = $permissionsVersion !== null && trim($permissionsVersion) !== ''
            ? $permissionsVersion
            : 'unspecified';
        $effectiveReturnRef = $returnEntityRef !== null && trim($returnEntityRef) !== ''
            ? $returnEntityRef
            : $counterpartyCompanyRef;

        if ($asOfDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $asOfDate) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.invalid_as_of_date',
                detail: 'SDUI as_of_date must use ISO YYYY-MM-DD format.',
                context: $this->sduiRefusalContext($effectivePermVersion, $effectiveReturnRef),
                httpStatusOverride: 422,
            );
        }

        if ($this->sduiSanitizer === null && $fieldPolicy !== null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'vertical_host.sdui_sanitizer_required',
                detail: 'SduiPayloadSanitizer is required when enforcing fieldPolicy (fail closed).',
                context: $this->sduiRefusalContext($effectivePermVersion, $effectiveReturnRef),
                httpStatusOverride: 500,
            );
        }

        if ($authorizationGuard !== null) {
            $preCheck = $authorizationGuard(
                $accountId,
                $companyId,
                self::SDUI_PLACEMENT_CODE,
                self::SDUI_REQUIRED_CAPABILITY,
            );
            if (isset($preCheck['permissions_version']) && $preCheck['permissions_version'] !== '') {
                $effectivePermVersion = $preCheck['permissions_version'];
            }
            if (! $preCheck['allowed']) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: $preCheck['reason_code'] ?? 'vertical_host.sdui_access_denied',
                    detail: sprintf('Placement "%s" is not authorized for this company or role.', self::SDUI_PLACEMENT_CODE),
                    context: $this->sduiRefusalContext($effectivePermVersion, $effectiveReturnRef),
                    httpStatusOverride: 403,
                );
            }
        }

        $timeoutMs = $this->computeBoundedTimeoutMs($deadlineMonotonicNs, $nowMonotonicNs, 100, self::SDUI_MAX_TIMEOUT_MS);
        $startedNs = $monotonicClockNs !== null ? $monotonicClockNs() : hrtime(true);

        $requestBody = [
            'counterparty_company_ref' => $counterpartyCompanyRef,
        ];
        if ($asOfDate !== null) {
            $requestBody['as_of_date'] = $asOfDate;
        }

        $response = ($this->transport)([
            'method' => 'POST',
            'path' => '/federated/v1/sdui/counterparty-balance',
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Proxyma-Profile' => self::ENDPOINT_PROFILE,
                'X-Proxyma-Auth-Strategy' => self::AUTH_STRATEGY,
                'X-Proxyma-Pii-Policy' => self::PII_POLICY,
                'FlexCrm-Account-Id' => $accountId,
                'FlexCrm-Company-Id' => $companyId,
            ],
            'body' => $this->canonicalizer->canonicalizeValue($requestBody, true),
            'timeout_ms' => $timeoutMs,
        ]);

        $finishedNs = $monotonicClockNs !== null ? $monotonicClockNs() : hrtime(true);
        $measuredElapsedMs = $finishedNs > $startedNs ? intdiv($finishedNs - $startedNs, 1_000_000) : 0;
        $reportedElapsedMs = isset($response['elapsed_ms']) && is_int($response['elapsed_ms'])
            ? $response['elapsed_ms']
            : 0;
        $elapsedMs = max($measuredElapsedMs, $reportedElapsedMs);

        // Post-call revocation check BEFORE exposing any bytes from a delayed upstream response (Z311).
        if ($authorizationGuard !== null) {
            $postCheck = $authorizationGuard(
                $accountId,
                $companyId,
                self::SDUI_PLACEMENT_CODE,
                self::SDUI_REQUIRED_CAPABILITY,
            );
            if (isset($postCheck['permissions_version']) && $postCheck['permissions_version'] !== '') {
                $effectivePermVersion = $postCheck['permissions_version'];
            }
            if (! $postCheck['allowed']) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: $postCheck['reason_code'] ?? 'vertical_host.sdui_access_revoked',
                    detail: 'SDUI response discarded because access was revoked while awaiting upstream.',
                    context: $this->sduiRefusalContext($effectivePermVersion, $effectiveReturnRef),
                    httpStatusOverride: 403,
                );
            }
        }

        if (($response['timed_out'] ?? false) === true || $elapsedMs > $timeoutMs || (int) ($response['status'] ?? 200) === 504) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'vertical_host.sdui_timeout_exceeded',
                detail: sprintf('SDUI widget exceeded timeout budget (%dms > %dms); stale slice or unavailable notice required.', $elapsedMs, $timeoutMs),
                context: [
                    'timeout_ms' => $timeoutMs,
                    'elapsed_ms' => $elapsedMs,
                    ...$this->sduiRefusalContext($effectivePermVersion, $effectiveReturnRef),
                ],
                httpStatusOverride: 504,
            );
        }

        if (array_key_exists('status', $response)) {
            $status = (int) $response['status'];
            if ($status < 200 || $status >= 300) {
                $mappedStatus = match ($status) {
                    401, 403 => 403,
                    409 => 409,
                    504 => 504,
                    default => 503,
                };
                throw new DomainProblem(
                    category: $mappedStatus === 403 ? ProblemCategory::Authorization : ProblemCategory::Unavailable,
                    errorCode: $mappedStatus === 403 ? 'vertical_host.sdui_access_denied' : 'vertical_host.sdui_upstream_error',
                    detail: sprintf('SDUI upstream returned HTTP %d.', $status),
                    context: [
                        'upstream_status' => $status,
                        ...$this->sduiRefusalContext($effectivePermVersion, $effectiveReturnRef),
                    ],
                    httpStatusOverride: $mappedStatus,
                );
            }
        }

        /** @var array<string, mixed>|string $rawPayload */
        $rawPayload = is_array($response['body'] ?? null) || is_string($response['body'] ?? null)
            ? $response['body']
            : [];

        $decoded = $this->decodeSduiPayloadArray($rawPayload, $effectivePermVersion, $effectiveReturnRef);

        // Strict schema version verification (C66b: reject unknown schema versions fail-closed).
        $schemaVersion = $decoded['schema_version'] ?? $decoded['schemaVersion'] ?? null;
        if ($schemaVersion !== null || $requireKnownSchemaVersion) {
            if (! is_string($schemaVersion) || ! in_array($schemaVersion, self::SDUI_ALLOWED_SCHEMA_VERSIONS, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'vertical_host.unknown_sdui_schema',
                    detail: 'SDUI response declared an unknown or missing schema version.',
                    context: [
                        'schema_version' => is_scalar($schemaVersion) ? (string) $schemaVersion : 'missing_or_invalid',
                        'allowed_schema_versions' => self::SDUI_ALLOWED_SCHEMA_VERSIONS,
                        ...$this->sduiRefusalContext($effectivePermVersion, $effectiveReturnRef),
                    ],
                    httpStatusOverride: 422,
                );
            }
        }

        // Reject forbidden external or executable links anywhere in counterparty balance SDUI response.
        $this->assertNoForbiddenSduiLinks($decoded, $effectivePermVersion, $effectiveReturnRef);

        if ($allowedDataFields !== null && isset($decoded['data']) && is_array($decoded['data']) && ! array_is_list($decoded['data'])) {
            $filteredData = [];
            foreach ($decoded['data'] as $k => $v) {
                if (in_array((string) $k, $allowedDataFields, true)) {
                    $filteredData[$k] = $v;
                }
            }
            $decoded['data'] = $filteredData;
        }

        if ($this->sduiSanitizer !== null) {
            return $this->sduiSanitizer->sanitize($decoded, $fieldPolicy);
        }

        return $this->canonicalizer->canonicalizeValue($decoded, true);
    }

    /**
     * @param array<string, mixed>|string $rawPayload
     * @return array<array-key, mixed>
     */
    private function decodeSduiPayloadArray(array|string $rawPayload, string $permissionsVersion, string $returnEntityRef): array
    {
        try {
            $canonical = is_string($rawPayload)
                ? $this->canonicalizer->canonicalize($rawPayload, true)
                : $this->canonicalizer->canonicalizeValue($rawPayload, true);
            $decoded = json_decode($canonical, true, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.invalid_sdui_payload',
                detail: 'SDUI payload failed strict RFC 8785 JSON validation.',
                context: $this->sduiRefusalContext($permissionsVersion, $returnEntityRef),
                httpStatusOverride: 422,
                previous: $e,
            );
        }

        if (! is_array($decoded)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.invalid_sdui_payload',
                detail: 'SDUI payload root must be a JSON object or array.',
                context: $this->sduiRefusalContext($permissionsVersion, $returnEntityRef),
                httpStatusOverride: 422,
            );
        }

        return $decoded;
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private function assertNoForbiddenSduiLinks(array $node, string $permissionsVersion, string $returnEntityRef): void
    {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $this->assertNoForbiddenSduiLinks($value, $permissionsVersion, $returnEntityRef);
                continue;
            }
            if (! is_string($value)) {
                continue;
            }
            $normalized = (string) (preg_replace('/[\x00-\x1f]+/', '', $value) ?? $value);
            $lowerKey = strtolower((string) $key);
            $isLinkKey = in_array($lowerKey, ['href', 'url', 'link', 'external_url', 'externalurl', 'redirect', 'return_url'], true);
            if (
                preg_match('/\A\s*(?:javascript|vbscript|data|vault|file):/i', $normalized) === 1
                || ($isLinkKey && preg_match('/\A\s*(?:https?:|\/\/)/i', $normalized) === 1)
                || preg_match('/\A\s*https?:\/\//i', $normalized) === 1
            ) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'vertical_host.unsafe_sdui_uri',
                    detail: sprintf('Forbidden external or executable URI rejected in SDUI field "%s".', (string) $key),
                    context: [
                        'field' => (string) $key,
                        ...$this->sduiRefusalContext($permissionsVersion, $returnEntityRef),
                    ],
                    httpStatusOverride: 422,
                );
            }
        }
    }

    /**
     * Fetches live connection status diagnostics over `Proxyma` mTLS (`GET /federated/v1/connection/status`,
     * `C74-BLK-02`, `DEV-C74-01`, `DEV-C74-02`).
     *
     * Enforces:
     * - `S04`: strictly outside any open PostgreSQL transaction.
     * - `S03`: monotonic deadline budget (`timeout_ms <= DEFAULT_MAX_TIMEOUT_MS`).
     * - `S02`: duplicate-free, zero-float RFC 8785 JSON validation when transport returns raw JSON string.
     * - `DEV-C74-02`: recursive rejection of forbidden secret/requisite keys with HTTP `422`.
     * - Network / `503` failures return `['reachable' => false, 'error_code' => ...]` preserving the pair.
     *
     * @param array<string, mixed> $authorized Output of `AiFinaFederatedModule::resolveConnectionStatusRead()`
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function fetchConnectionStatus(
        string $accountId,
        string $companyId,
        array $authorized,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): array {
        $this->assertOutsideDatabaseTransaction('fetchConnectionStatus');
        $timeoutMs = $this->computeBoundedTimeoutMs($deadlineMonotonicNs, $nowMonotonicNs, 200, self::DEFAULT_MAX_TIMEOUT_MS);

        $query = http_build_query([
            'expected_org_id' => (string) ($authorized['org_id'] ?? ''),
            'installation_id' => (string) ($authorized['installation_id'] ?? ''),
            'mapping_version' => (string) ($authorized['mapping_version'] ?? ''),
            'assignment_epoch' => (int) ($authorized['assignment_epoch'] ?? 0),
            'action' => AiFinaFederatedModule::CONNECTION_STATUS_ALLOWED_ACTION,
        ], '', '&', PHP_QUERY_RFC3986);

        $response = ($this->transport)([
            'method' => 'GET',
            'path' => AiFinaFederatedModule::CONNECTION_STATUS_READ_PATH.'?'.$query,
            'headers' => [
                'Accept' => 'application/json',
                'X-Proxyma-Profile' => self::ENDPOINT_PROFILE,
                'X-Proxyma-Auth-Strategy' => self::AUTH_STRATEGY,
                'X-Proxyma-Pii-Policy' => self::PII_POLICY,
                'FlexCrm-Account-Id' => $accountId,
                'FlexCrm-Company-Id' => $companyId,
            ],
            'body' => null,
            'timeout_ms' => $timeoutMs,
        ]);

        $status = (int) ($response['status'] ?? 503);
        $rawBody = $response['body'] ?? null;

        if ($status === 0 || $status === 502 || $status === 503 || $status === 504) {
            $errCode = is_array($rawBody) && is_string($rawBody['error_code'] ?? null) && trim($rawBody['error_code']) !== ''
                ? trim($rawBody['error_code'])
                : ($status === 504 ? 'upstream_timeout' : 'upstream_unavailable');

            return [
                'reachable' => false,
                'error_code' => $errCode,
            ];
        }

        if (is_string($rawBody)) {
            if (trim($rawBody) === '') {
                return [
                    'reachable' => false,
                    'error_code' => 'upstream_empty_body',
                ];
            }
            try {
                $canonical = $this->canonicalizer->canonicalize($rawBody, true);
                /** @var mixed $decoded */
                $decoded = json_decode($canonical, true, 32, JSON_THROW_ON_ERROR);
            } catch (DuplicateJsonKeyException|JsonException) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'aifina.connection_status_contract_invalid',
                    detail: 'Upstream connection status response is not valid duplicate-free zero-float JSON.',
                    httpStatusOverride: 422,
                );
            }
            if (! is_array($decoded)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'aifina.connection_status_contract_invalid',
                    detail: 'Upstream connection status response must decode to a JSON object.',
                    httpStatusOverride: 422,
                );
            }
            $body = $decoded;
        } elseif (is_array($rawBody)) {
            $body = $rawBody;
        } else {
            return [
                'reachable' => false,
                'error_code' => 'upstream_invalid_body',
            ];
        }

        $forbidden = $this->findForbiddenConnectionKey($body);
        if ($forbidden !== null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.connection_status_payload_unsafe',
                detail: sprintf('Diagnostic payload must not contain credential or requisite field "%s".', $forbidden),
                context: [
                    'placement_code' => AiFinaFederatedModule::CONNECTION_STATUS_PLACEMENT_CODE,
                    'existing_pair_preserved' => true,
                    'allows_rebind' => false,
                    'grants_transfer_rights' => false,
                    'effects_created' => 0,
                ],
                httpStatusOverride: 422,
            );
        }

        if ($status >= 400) {
            $errorCode = is_string($body['error_code'] ?? null) && trim($body['error_code']) !== ''
                ? trim($body['error_code'])
                : (is_string($body['code'] ?? null) && trim($body['code']) !== ''
                    ? trim($body['code'])
                    : ($status === 403 ? 'aifina.connection_status_access_denied'
                        : ($status === 409 ? 'aifina.connection_pair_mismatch' : 'aifina.connection_status_payload_unsafe')));
            $detail = is_string($body['detail'] ?? null) && trim($body['detail']) !== ''
                ? trim($body['detail'])
                : sprintf('Upstream connection status returned HTTP %d.', $status);
            $mappedStatus = in_array($status, [403, 409, 422], true) ? $status : 422;
            $category = match ($mappedStatus) {
                403 => ProblemCategory::Authorization,
                409 => ProblemCategory::Conflict,
                default => ProblemCategory::Validation,
            };

            throw new DomainProblem(
                category: $category,
                errorCode: $errorCode,
                detail: $detail,
                context: [
                    'placement_code' => AiFinaFederatedModule::CONNECTION_STATUS_PLACEMENT_CODE,
                    'return_parent' => AiFinaFederatedModule::CONNECTION_STATUS_RETURN_PARENT,
                    'existing_pair_preserved' => true,
                    'allows_rebind' => false,
                    'grants_transfer_rights' => false,
                    'effects_created' => 0,
                ],
                httpStatusOverride: $mappedStatus,
            );
        }

        return $body;
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private function findForbiddenConnectionKey(array $payload): ?string
    {
        foreach ($payload as $key => $value) {
            if (is_string($key) && in_array(strtolower(trim($key)), AiFinaFederatedModule::FORBIDDEN_SECRET_KEYS, true)) {
                return $key;
            }
            if (is_array($value)) {
                $nested = $this->findForbiddenConnectionKey($value);
                if ($nested !== null) {
                    return $nested;
                }
            }
        }

        return null;
    }

    /**
     * @return array{placement_code: string, permissions_version: string, return_entity_ref: string, effects_created: int}
     */
    private function sduiRefusalContext(string $permissionsVersion, string $returnEntityRef): array
    {
        return [
            'placement_code' => self::SDUI_PLACEMENT_CODE,
            'permissions_version' => $permissionsVersion,
            'return_entity_ref' => $returnEntityRef,
            'effects_created' => 0,
        ];
    }

    private function assertOutsideDatabaseTransaction(string $method): void
    {
        if ($this->scopedDatabase !== null && $this->scopedDatabase->isActive()) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'vertical_host.external_io_inside_tx_forbidden',
                detail: sprintf('S04 violation: ProxymaSiblingGateway::%s() must never run inside an open scoped DB transaction.', $method),
                httpStatusOverride: 500,
            );
        }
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
