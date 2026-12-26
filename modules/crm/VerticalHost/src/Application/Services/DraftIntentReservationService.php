<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Services;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Domain\Entities\BasisLink;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\SiblingF3WriteAdmissionGuard;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * C46 — Reserves one F3 draft creation intent (`k4`/`o4`) and its transactional outbox entry
 * under a non-blocking transaction-scoped lock on permanent basis `B`, strictly AFTER C47a
 * write admission succeeds and strictly BEFORE any outbound network call (`S01`, `S04`, `S05`).
 *
 * Guarantees:
 * - Zero intents, zero basis links, and zero outbox entries for followers, F2 targets, or
 *   unapproved background event triggers (`Z288`).
 * - Exact replay with the same `(B, k4, h4, revision)` returns the existing `o4` without
 *   creating a second intent or outbox message.
 * - Body tampering (`h4` mismatch with same `k4`) or new revision on an occupied basis (`X/5`
 *   over `X/4`) fails closed with `409 Conflict` without mutating the existing reservation (`Z291`).
 * - Failed outbox write rolls back the entire transaction (atomic link + intent + outbox, `Z290`).
 * - Retry after `uncertain`/`unknown` requires proven absence of remote effect and a matching
 *   fence token (`Z290`).
 */
final readonly class DraftIntentReservationService
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private ConnectionInterface $db,
        private SiblingF3WriteAdmissionGuard $writeAdmissionGuard,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private ?Closure $clock = null,
    ) {}

    /**
     * Authorizes via C47a and atomically reserves `(basis_link, sync_intent, outbox_record)`
     * inside a single local DB transaction with zero external network I/O.
     *
     * @param array<string, string> $headers
     * @param array<string, string> $verifyingKeysByKid
     * @param list<string> $grantedCapabilities
     * @param list<string> $visibleDirectionIds
     * @param array<string, array{expires_at_ms: int, method: string, target: string}> $replayStore
     * @param ?Closure(array<string, mixed>): void $outboxWriter Runs inside the SAME DB transaction ONLY when `reserved === true`.
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function reserve(
        string $method,
        string $path,
        array $headers,
        string $rawBody,
        ?string $sessionId,
        ?string $expectedCsrfToken,
        OperationContext $ctx,
        string $targetProfile,
        string $confirmationToken,
        array $verifyingKeysByKid,
        int $nowUnix,
        array $grantedCapabilities,
        array $visibleDirectionIds,
        string $seatAllocationId,
        string $seatAccessMode,
        bool $seatReadOnlyOverQuota,
        bool $aifinaLeaseConfirmed,
        int $currentAifinaPolicyEpoch,
        int $currentMappingVersion,
        int $currentAssignmentEpoch,
        int $currentAppSeatEpoch,
        int $expectedAppSeatEpoch,
        int $roleEpoch,
        int $appGrantEpoch,
        array &$replayStore,
        string $configuredLeaderMode,
        string $incomingRole,
        ?string $installationId = null,
        ?string $requestedAction = null,
        ?Closure $outboxWriter = null,
        string $backRoute = '/crm/deals',
    ): array {
        $versions = [
            'crm_policy_epoch' => $ctx->policyEpoch,
            'aifina_policy_epoch' => $currentAifinaPolicyEpoch,
            'mapping_version' => $currentMappingVersion,
            'assignment_epoch' => $currentAssignmentEpoch,
            'app_seat_epoch' => $currentAppSeatEpoch,
            'role_epoch' => $roleEpoch,
            'app_grant_epoch' => $appGrantEpoch,
        ];

        // 1. Refuse follower-only inputs before acquiring any reservation or consuming jti.
        if (! in_array($configuredLeaderMode, ['command', 'event'], true)) {
            $problem = new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'commerce.leader_mode_unconfigured',
                detail: 'Leader mode must be explicitly set to "command" or "event" before reservation.',
                httpStatusOverride: 409,
            );

            return SiblingF3WriteAdmissionGuard::buildRefusalEnvelope($problem, $versions, $backRoute, 'select_leader_mode');
        }

        if ($incomingRole !== $configuredLeaderMode) {
            $problem = new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'commerce.follower_cannot_reserve',
                detail: sprintf('Incoming "%s" is follower when leader mode is "%s"; zero intents created.', $incomingRole, $configuredLeaderMode),
                httpStatusOverride: 409,
            );

            return SiblingF3WriteAdmissionGuard::buildRefusalEnvelope($problem, $versions, $backRoute, 'reconcile_existing_attempt');
        }

        // 2. Enforce C47a write admission bound to B, k4, h4, mode, delegation, seat, m3, c4, p7, and jti.
        try {
            $admission = $this->writeAdmissionGuard->authorizeBeforeWrite(
                method: $method,
                path: $path,
                headers: $headers,
                rawBody: $rawBody,
                sessionId: $sessionId,
                expectedCsrfToken: $expectedCsrfToken,
                ctx: $ctx,
                targetProfile: $targetProfile,
                confirmationToken: $confirmationToken,
                verifyingKeysByKid: $verifyingKeysByKid,
                nowUnix: $nowUnix,
                grantedCapabilities: $grantedCapabilities,
                visibleDirectionIds: $visibleDirectionIds,
                seatAllocationId: $seatAllocationId,
                seatAccessMode: $seatAccessMode,
                seatReadOnlyOverQuota: $seatReadOnlyOverQuota,
                aifinaLeaseConfirmed: $aifinaLeaseConfirmed,
                currentAifinaPolicyEpoch: $currentAifinaPolicyEpoch,
                currentMappingVersion: $currentMappingVersion,
                currentAssignmentEpoch: $currentAssignmentEpoch,
                currentAppSeatEpoch: $currentAppSeatEpoch,
                expectedAppSeatEpoch: $expectedAppSeatEpoch,
                roleEpoch: $roleEpoch,
                appGrantEpoch: $appGrantEpoch,
                replayStore: $replayStore,
                configuredLeaderMode: $configuredLeaderMode,
                installationId: $installationId,
                requestedAction: $requestedAction,
            );
        } catch (DomainProblem $e) {
            return SiblingF3WriteAdmissionGuard::buildRefusalEnvelope($e, $versions, $backRoute);
        }

        // 3. Parse validated v2 contract payload strictly (zero floats, canonical JCS).
        $decoded = $this->extractReservationPayload($rawBody, $admission, $ctx);
        $now = ($this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
        $nowIso = $now->format('Y-m-d\TH:i:s.u\Z');
        $intentId = UuidV7::generate();
        $linkId = UuidV7::generate();
        $accountId = $ctx->accountId->value;
        $companyId = $ctx->activeCompanyId !== null ? $ctx->activeCompanyId->value : '';

        // 4. Atomic local DB transaction under non-blocking lock on B (zero network I/O).
        try {
            /** @var array<string, mixed> $result */
            $result = $this->db->transaction(function () use (
                $intentId,
                $linkId,
                $accountId,
                $companyId,
                $decoded,
                $admission,
                $incomingRole,
                $nowIso,
                $outboxWriter,
                $versions,
            ): array {
                $rows = $this->db->select(
                    <<<'SQL'
                        SELECT * FROM integration.aifina_reserve_draft_intent_v2(
                            ?::uuid, ?::uuid, ?::uuid, ?::uuid,
                            ?, ?, ?, ?, ?, ?, ?, ?, ?,
                            ?::uuid, ?, ?, ?::integer, ?, ?, ?, ?,
                            ?::bigint, ?::bigint, ?::bigint, ?::jsonb,
                            ?::integer, ?::integer, ?::integer, ?::integer, ?::integer,
                            ?, ?::timestamptz
                        )
                        SQL,
                    [
                        $intentId,
                        $linkId,
                        $accountId,
                        $companyId,
                        $decoded['installation_id'],
                        $decoded['environment'],
                        $decoded['tenant_org_id'],
                        $decoded['external_system'],
                        $decoded['source_kind'],
                        $decoded['source_id'],
                        $decoded['target_kind'],
                        $decoded['settlement_part_id'],
                        $admission['basis_key_sha256'],
                        $decoded['operation_id'],
                        $admission['attempt_key'],
                        $admission['body_digest_sha256'],
                        $admission['snapshot_revision'],
                        $admission['leader_mode'],
                        $incomingRole,
                        $admission['delegation_ref'],
                        '62.01',
                        $decoded['total_net_minor'],
                        $decoded['total_vat_minor'],
                        $decoded['total_gross_minor'],
                        $decoded['canonical_json'],
                        $versions['crm_policy_epoch'],
                        $versions['aifina_policy_epoch'],
                        $versions['mapping_version'],
                        $versions['assignment_epoch'],
                        $versions['app_seat_epoch'],
                        $admission['jti'],
                        $nowIso,
                    ],
                );

                $row = (array) ($rows[0] ?? []);
                $reserved = (bool) ($row['reserved'] ?? false);
                $outcome = (string) ($row['outcome'] ?? 'unknown');

                if ($reserved && $outboxWriter !== null) {
                    $outboxWriter([
                        'event_type' => 'commerce.invoice.create_draft.v2',
                        'intent_id' => (string) ($row['intent_id'] ?? $intentId),
                        'link_id' => (string) ($row['link_id'] ?? $linkId),
                        'operation_id' => (string) ($row['operation_id'] ?? $decoded['operation_id']),
                        'basis_key_sha256' => $admission['basis_key_sha256'],
                        'attempt_key' => $admission['attempt_key'],
                        'body_digest_sha256' => $admission['body_digest_sha256'],
                        'snapshot_revision' => $admission['snapshot_revision'],
                        'leader_mode' => $admission['leader_mode'],
                        'delegation_ref' => $admission['delegation_ref'],
                        'account_id' => $accountId,
                        'company_id' => $companyId,
                        'payload_jcs' => $decoded['canonical_json'],
                        'occurred_at' => $nowIso,
                    ]);
                }

                return [
                    'allowed' => $reserved || $outcome === 'existing_attempt',
                    'reserved' => $reserved,
                    'outcome' => $outcome,
                    'intent_id' => isset($row['intent_id']) && is_string($row['intent_id']) ? $row['intent_id'] : null,
                    'link_id' => isset($row['link_id']) && is_string($row['link_id']) ? $row['link_id'] : null,
                    'operation_id' => isset($row['operation_id']) && is_string($row['operation_id']) ? $row['operation_id'] : null,
                    'basis_key_sha256' => $admission['basis_key_sha256'],
                    'attempt_key' => $admission['attempt_key'],
                    'body_digest_sha256' => $admission['body_digest_sha256'],
                    'snapshot_revision' => isset($row['snapshot_revision']) ? (int) $row['snapshot_revision'] : $admission['snapshot_revision'],
                    'delivery_state' => isset($row['delivery_state']) && is_string($row['delivery_state']) ? $row['delivery_state'] : null,
                    'link_state' => isset($row['link_state']) && is_string($row['link_state']) ? $row['link_state'] : null,
                    'fence_token' => isset($row['fence_token']) ? (int) $row['fence_token'] : 0,
                    'target_doc_id' => isset($row['target_doc_id']) && is_string($row['target_doc_id']) ? $row['target_doc_id'] : null,
                    'cursor_seq' => isset($row['cursor_seq']) ? (int) $row['cursor_seq'] : null,
                    'versions' => $versions,
                    'effects' => [
                        'write_requests' => 0,
                        'intents_created' => $reserved ? 1 : 0,
                        'drafts_created' => 0,
                        'leases_acquired' => 0,
                        'dispatches_sent' => 0,
                        'outbox_written' => $reserved && $outboxWriter !== null ? 1 : 0,
                    ],
                ];
            });

            return $result;
        } catch (QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            $msg = $e->getMessage();

            if ($sqlState === '23505') {
                $errorCode = str_contains($msg, 'payload digest conflict')
                    ? 'commerce.draft_payload_digest_conflict'
                    : (str_contains($msg, 'revision conflict')
                        ? 'commerce.draft_basis_revision_conflict'
                        : 'commerce.draft_basis_occupied');
                $problem = new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: $errorCode,
                    detail: 'Occupied basis conflict: existing reservation was preserved without modification.',
                    httpStatusOverride: 409,
                    previous: $e,
                );

                return SiblingF3WriteAdmissionGuard::buildRefusalEnvelope(
                    $problem,
                    $versions,
                    $backRoute,
                    $errorCode === 'commerce.draft_basis_revision_conflict'
                        ? 'compare_revisions_and_confirm'
                        : 'open_existing_attempt',
                );
            }

            if ($sqlState === '55P03') {
                $problem = new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'commerce.draft_basis_locked',
                    detail: 'Basis lock is currently held by another reservation transaction.',
                    httpStatusOverride: 409,
                    previous: $e,
                );

                return SiblingF3WriteAdmissionGuard::buildRefusalEnvelope($problem, $versions, $backRoute, 'retry_after_check');
            }

            if ($sqlState === '42501') {
                $problem = new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'commerce.draft_reservation_forbidden',
                    detail: 'Reservation rejected by tenant, company, or delegation policy.',
                    httpStatusOverride: 403,
                    previous: $e,
                );

                return SiblingF3WriteAdmissionGuard::buildRefusalEnvelope($problem, $versions, $backRoute);
            }

            throw $e;
        } catch (Throwable $e) {
            throw $e;
        }
    }

    /**
     * Authorizes a single retry of an existing `o4` ONLY after absence of remote effect is
     * explicitly proven AND the stale worker fence token matches (`Z290`).
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function authorizeRetryAfterProvenAbsence(
        string $accountId,
        string $companyId,
        string $basisKeySha256,
        string $operationId,
        string $attemptKey,
        string $bodyDigestSha256,
        int $expectedFenceToken,
        ?string $absenceProofRef,
    ): array {
        if ($absenceProofRef === null || trim($absenceProofRef) === '') {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'commerce.retry_absence_unproven',
                detail: 'Retry is strictly forbidden while remote effect absence is unproven.',
                httpStatusOverride: 409,
            );
        }

        $now = ($this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));

        $rows = $this->db->select(
            <<<'SQL'
                SELECT * FROM integration.aifina_authorize_draft_retry_v2(
                    ?::uuid, ?::uuid, ?, ?::uuid, ?, ?, ?::bigint, ?, ?::timestamptz
                )
                SQL,
            [
                $accountId,
                $companyId,
                $basisKeySha256,
                $operationId,
                $attemptKey,
                $bodyDigestSha256,
                $expectedFenceToken,
                trim($absenceProofRef),
                $now->format('Y-m-d\TH:i:s.u\Z'),
            ],
        );

        $row = (array) ($rows[0] ?? []);

        return [
            'authorized' => (bool) ($row['authorized'] ?? false),
            'fence_token' => (int) ($row['fence_token'] ?? 0),
            'operation_id' => (string) ($row['operation_id'] ?? $operationId),
            'attempt_key' => trim((string) ($row['attempt_key'] ?? $attemptKey)),
            'body_digest_sha256' => trim((string) ($row['body_digest_sha256'] ?? $bodyDigestSha256)),
            'delivery_state' => (string) ($row['delivery_state'] ?? 'pending'),
            'link_state' => (string) ($row['link_state'] ?? 'ready'),
        ];
    }

    /**
     * Atomically updates both intent and basis link state using monotonic fence token check.
     *
     * @return array{updated: bool, fence_token: ?int, delivery_state: ?string, link_state: ?string}
     */
    #[\NoDiscard]
    public function transitionState(
        string $accountId,
        string $companyId,
        string $basisKeySha256,
        string $operationId,
        int $expectedFenceToken,
        string $nextDeliveryState,
        string $nextLinkState,
        ?string $errorCode = null,
        ?string $targetDocId = null,
        ?string $cmdReceiptId = null,
    ): array {
        $now = ($this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));

        $rows = $this->db->select(
            <<<'SQL'
                SELECT * FROM integration.aifina_mark_draft_intent_state_v2(
                    ?::uuid, ?::uuid, ?, ?::uuid, ?::bigint, ?, ?, ?, ?, ?, ?::timestamptz
                )
                SQL,
            [
                $accountId,
                $companyId,
                $basisKeySha256,
                $operationId,
                $expectedFenceToken,
                $nextDeliveryState,
                $nextLinkState,
                $errorCode,
                $targetDocId,
                $cmdReceiptId,
                $now->format('Y-m-d\TH:i:s.u\Z'),
            ],
        );

        $row = (array) ($rows[0] ?? []);

        return [
            'updated' => (bool) ($row['updated'] ?? false),
            'fence_token' => isset($row['fence_token']) ? (int) $row['fence_token'] : null,
            'delivery_state' => isset($row['delivery_state']) && is_string($row['delivery_state']) ? $row['delivery_state'] : null,
            'link_state' => isset($row['link_state']) && is_string($row['link_state']) ? $row['link_state'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $admission
     * @return array{
     *   installation_id: string,
     *   environment: string,
     *   tenant_org_id: string,
     *   external_system: string,
     *   source_kind: string,
     *   source_id: string,
     *   target_kind: string,
     *   settlement_part_id: string,
     *   operation_id: string,
     *   total_net_minor: int,
     *   total_vat_minor: int,
     *   total_gross_minor: int,
     *   canonical_json: string
     * }
     */
    private function extractReservationPayload(string $rawBody, array $admission, OperationContext $ctx): array
    {
        $canonicalJson = $this->canonicalizer->canonicalize($rawBody, true);
        /** @var mixed $decoded */
        $decoded = json_decode($canonicalJson, true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_draft_payload',
                detail: 'Draft reservation payload must be a JSON object.',
                httpStatusOverride: 422,
            );
        }

        /** @var array<string, mixed> $basis */
        $basis = is_array($decoded['basis'] ?? null) ? $decoded['basis'] : [];
        /** @var array<string, mixed> $attempt */
        $attempt = is_array($decoded['attempt'] ?? null) ? $decoded['attempt'] : [];
        /** @var array<string, mixed> $document */
        $document = is_array($decoded['document'] ?? null) ? $decoded['document'] : [];
        /** @var array<string, mixed> $totals */
        $totals = is_array($document['totals'] ?? null) ? $document['totals'] : [];

        $installationId = (string) ($basis['installationId'] ?? '');
        $environment = (string) ($basis['environment'] ?? '');
        $tenantOrgId = (string) ($basis['tenantOrgId'] ?? '');
        $externalSystem = (string) ($basis['externalSystem'] ?? '');
        $sourceKind = (string) ($basis['sourceKind'] ?? '');
        $sourceId = (string) ($basis['sourceId'] ?? '');
        $targetKind = (string) ($basis['targetKind'] ?? '');
        $settlementPartId = (string) ($basis['settlementPartId'] ?? '');

        $recomputedBasis = BasisLink::computeBasisKeySha256(
            installationId: $installationId,
            environment: $environment,
            accountId: $ctx->accountId->value,
            companyId: $ctx->activeCompanyId !== null ? $ctx->activeCompanyId->value : '',
            tenantOrgId: $tenantOrgId,
            externalSystem: $externalSystem,
            sourceKind: $sourceKind,
            sourceId: $sourceId,
            targetKind: $targetKind,
            settlementPartId: $settlementPartId,
            canonicalizer: $this->canonicalizer,
        );

        if (! hash_equals($recomputedBasis, (string) ($admission['basis_key_sha256'] ?? ''))) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.basis_key_mismatch',
                detail: 'Recomputed basis key B does not match admitted basis key.',
                httpStatusOverride: 422,
            );
        }

        $netMinor = self::parseWireMinor($totals['net'] ?? null, 'document.totals.net');
        $vatMinor = self::parseWireMinor($totals['vat'] ?? null, 'document.totals.vat');
        $grossMinor = self::parseWireMinor($totals['gross'] ?? null, 'document.totals.gross');

        if ($grossMinor !== $netMinor + $vatMinor) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.money_total_mismatch',
                detail: 'document.totals.gross must equal net + vat in minor units.',
                httpStatusOverride: 422,
            );
        }

        return [
            'installation_id' => $installationId,
            'environment' => $environment,
            'tenant_org_id' => $tenantOrgId,
            'external_system' => $externalSystem,
            'source_kind' => $sourceKind,
            'source_id' => $sourceId,
            'target_kind' => $targetKind,
            'settlement_part_id' => $settlementPartId,
            'operation_id' => (string) ($attempt['operationId'] ?? ''),
            'total_net_minor' => $netMinor,
            'total_vat_minor' => $vatMinor,
            'total_gross_minor' => $grossMinor,
            'canonical_json' => $canonicalJson,
        ];
    }

    private static function parseWireMinor(mixed $value, string $field): int
    {
        if (! is_array($value) || ! is_string($value['minor'] ?? null) || preg_match('/\A-?[0-9]+\z/', $value['minor']) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_wire_money',
                detail: sprintf('Field "%s.minor" must be a decimal integer string (zero floats).', $field),
                httpStatusOverride: 422,
            );
        }

        return (int) $value['minor'];
    }
}
