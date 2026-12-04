<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\StreamingJsonLexer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Application\Ports\ConfirmationStore;
use FlexCrm\Modules\AgentRuntime\Contracts\RuntimeFailure;
use FlexCrm\Modules\AgentRuntime\Contracts\ToolCommand;
use FlexCrm\Modules\AgentRuntime\Contracts\ToolHandler;
use FlexCrm\Modules\AgentRuntime\Contracts\ToolRisk;
use FlexCrm\Modules\AgentRuntime\Domain\SealedPayload;
use FlexCrm\Modules\AgentRuntime\Domain\ToolPreview;
use JsonException;
use stdClass;

/**
 * Unified 2-phase server-side HITL `ConfirmationGate` (`CF-19`, `ADR-N31`):
 * - Serves both MCP `elicitation/create` (`InputRequiredResult`) and CRM REST
 *   `POST /v1/confirmations/{gateId}/{approve,reject}`.
 * - Enforces `TTL <= 300s`, RFC 8785 JCS SHA-256 `at1:` payload digest with explicit
 *   PHP 8.6 whitespace mask `trim($v, " \n\r\t\v")` preserving `\f`, duplicate JSON key
 *   rejection (`S02`), 24-hour (`86400s`) `at1:` idempotency locking, and OCC drift release.
 * - Preserves backwards compatibility with legacy `prepare()` / `arguments()` callers.
 */
final readonly class ConfirmationGate
{
    public const int MIN_TTL_SECONDS = 1;
    public const int MAX_TTL_SECONDS = 300;
    public const int IDEMPOTENCY_LOCK_TTL_SECONDS = 86_400;

    /**
     * Explicit PHP 8.6 trim mask omitting `\f` (`0x0C`) so RFC 8785 JCS hashes remain deterministic (`S02`).
     */
    public const string PHP86_SAFE_TRIM_MASK = " \n\r\t\v";

    private const string AT1_KEY_PATTERN = '/\Aat1:[0-9a-f]{64}\z/';

    /**
     * @param ?Closure(array<string, mixed>): void $gateSaver
     * @param ?Closure(string, string, string): ?array<string, mixed> $gateLoader
     * @param ?Closure(string, string, string, array<string, mixed>): void $gateUpdater
     * @param ?Closure(string, string, string, string, int): bool $idempotencyLockAcquirer
     * @param ?Closure(string, string, string, string, string): void $idempotencyLockReleaser
     * @param ?Closure(): int $clockUnix
     * @param ?Closure(string, string, string): int $staleScopeInvalidator
     */
    public function __construct(
        private ?ConfirmationStore $store = null,
        private ?ArgumentsFingerprint $fingerprints = null,
        private ?TenantPayloadCipher $cipher = null,
        private ?Closure $gateSaver = null,
        private ?Closure $gateLoader = null,
        private ?Closure $gateUpdater = null,
        private ?Closure $idempotencyLockAcquirer = null,
        private ?Closure $idempotencyLockReleaser = null,
        private ?Closure $clockUnix = null,
        private ?Closure $staleScopeInvalidator = null,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    /**
     * Fail-closed named constructor for E10.2 2-phase HITL workflows requiring all persistence and lock ports.
     *
     * @param Closure(array<string, mixed>): void $saveGate
     * @param Closure(string, string, string): ?array<string, mixed> $loadGate
     * @param Closure(string, string, string, array<string, mixed>): void $updateGate
     * @param Closure(string, string, string, string, int): bool $acquireIdempotencyLock
     * @param Closure(string, string, string, string, string): void $releaseIdempotencyLock
     * @param Closure(): int $clockUnix
     * @param ?Closure(string, string, string): int $invalidateByHostScopeHash
     */
    #[\NoDiscard]
    public static function forTwoPhase(
        Closure $saveGate,
        Closure $loadGate,
        Closure $updateGate,
        Closure $acquireIdempotencyLock,
        Closure $releaseIdempotencyLock,
        Closure $clockUnix,
        ?Closure $invalidateByHostScopeHash = null,
        ?JcsCanonicalizer $jcs = null,
    ): self {
        return new self(
            gateSaver: $saveGate,
            gateLoader: $loadGate,
            gateUpdater: $updateGate,
            idempotencyLockAcquirer: $acquireIdempotencyLock,
            idempotencyLockReleaser: $releaseIdempotencyLock,
            clockUnix: $clockUnix,
            staleScopeInvalidator: $invalidateByHostScopeHash,
            jcs: $jcs ?? new JcsCanonicalizer(),
        );
    }

    /**
     * Explicit PHP 8.6 safe trim preserving `\f` (`0x0C`) before RFC 8785 JCS canonicalization.
     */
    #[\NoDiscard]
    public static function trimSafe(string $value): string
    {
        return trim($value, self::PHP86_SAFE_TRIM_MASK);
    }

    /**
     * Computes deterministic `at1:<sha256>` over RFC 8785 JCS `{account_id, company_id, tool, args, entity_id, expected_version}`.
     * Rejects duplicate JSON keys (when `$rawArgsJson` is supplied) and all floating-point numbers (`S02`).
     *
     * @param array<string, mixed> $args
     */
    #[\NoDiscard]
    public static function computePayloadJcsHash(
        string $accountId,
        string $companyId,
        string $tool,
        array $args,
        ?string $entityId = null,
        ?int $expectedVersion = null,
        ?string $rawArgsJson = null,
        ?JcsCanonicalizer $jcs = null,
    ): string {
        if ($rawArgsJson !== null) {
            self::assertLexicalJsonSafe($rawArgsJson);
        }

        $canonicalizer = $jcs ?? new JcsCanonicalizer();
        $payload = [
            'account_id' => self::trimSafe($accountId),
            'company_id' => self::trimSafe($companyId),
            'tool' => self::trimSafe($tool),
            'args' => self::sanitizeArgsRecursive($args),
            'entity_id' => $entityId !== null ? self::trimSafe($entityId) : null,
            'expected_version' => $expectedVersion,
        ];

        try {
            $canonical = $canonicalizer->canonicalizeValue($payload, zeroFloat: true);
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.confirmation_payload_invalid',
                detail: 'ConfirmationGate payload failed RFC 8785 JCS zero-float canonicalization: '.$exception->getMessage(),
                httpStatusOverride: 422,
                previous: $exception,
            );
        }

        return 'at1:'.hash('sha256', $canonical);
    }

    /**
     * Phase 1 (`ConfirmationGate::createGate`): persists a 2-phase HITL gate (`TTL <= 300s`, `at1:` JCS hash,
     * `host_scope_hash`, `taint_escalated`, `diff_preview`, `expected_entity_version`) and returns MCP `InputRequiredResult`.
     *
     * @param array<string, mixed> $args
     * @param array<string, mixed> $diffPreview
     * @param list<string> $requiredPermissions
     * @param array{pol: int, rev: int, rol: int, seat: int} $epochsAtCreate
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function createGate(
        string $accountId,
        string $companyId,
        string $requesterActorId,
        string $requesterRoleId,
        string $toolName,
        string $operationId,
        string $ownerCell,
        array $args,
        string $hostScopeHash,
        string $requiredTariffSlot,
        ?string $requiredTariffFeature,
        ?string $requiredAppSeat,
        array $requiredPermissions,
        array $epochsAtCreate,
        ?string $entityId = null,
        ?int $expectedEntityVersion = null,
        array $diffPreview = [],
        string $confirmationMode = 'required',
        bool $fourEyesRequired = false,
        bool $taintEscalated = false,
        int $ttlSeconds = self::MAX_TTL_SECONDS,
        ?string $runId = null,
        ?string $rawArgsJson = null,
    ): array {
        if ($this->gateSaver === null || $this->clockUnix === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.confirmation_gate_store_unavailable',
                detail: 'ConfirmationGate 2-phase persistence store is not configured.',
                httpStatusOverride: 503,
            );
        }

        if ($ttlSeconds < self::MIN_TTL_SECONDS || $ttlSeconds > self::MAX_TTL_SECONDS) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.confirmation_ttl_invalid',
                detail: sprintf('ConfirmationGate TTL must be within [%d..%d] seconds; got %d.', self::MIN_TTL_SECONDS, self::MAX_TTL_SECONDS, $ttlSeconds),
                httpStatusOverride: 422,
            );
        }

        if (! in_array($confirmationMode, ['required', 'always_two_phase'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.confirmation_mode_invalid',
                detail: sprintf('Unsupported ConfirmationGate mode "%s".', $confirmationMode),
                httpStatusOverride: 422,
            );
        }

        foreach ($requiredPermissions as $permission) {
            if ($permission === '' || str_contains($permission, '*')) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'ai.wildcard_capability_forbidden',
                    detail: sprintf('S11 Violation: wildcard or empty capability "%s" is forbidden in ConfirmationGate.', $permission),
                    httpStatusOverride: 403,
                );
            }
        }

        $sanitizedArgs = self::sanitizeArgsRecursive($args);
        $payloadJcsHash = self::computePayloadJcsHash(
            accountId: $accountId,
            companyId: $companyId,
            tool: $toolName,
            args: $sanitizedArgs,
            entityId: $entityId,
            expectedVersion: $expectedEntityVersion,
            rawArgsJson: $rawArgsJson,
            jcs: $this->jcs,
        );

        $now = ($this->clockUnix)();
        $expiresAt = $now + $ttlSeconds;
        $gateId = UuidV7::generate();
        $effectiveFourEyes = $fourEyesRequired || $confirmationMode === 'always_two_phase';

        $record = [
            'gate_id' => $gateId,
            'account_id' => self::trimSafe($accountId),
            'company_id' => self::trimSafe($companyId),
            'run_id' => $runId,
            'requester_actor_id' => self::trimSafe($requesterActorId),
            'requester_role_id' => self::trimSafe($requesterRoleId),
            'tool_name' => self::trimSafe($toolName),
            'operation_id' => self::trimSafe($operationId),
            'owner_cell' => self::trimSafe($ownerCell),
            'args' => $sanitizedArgs,
            'entity_id' => $entityId !== null ? self::trimSafe($entityId) : null,
            'expected_entity_version' => $expectedEntityVersion,
            'diff_preview' => $diffPreview,
            'payload_jcs_hash' => $payloadJcsHash,
            'host_scope_hash' => self::trimSafe($hostScopeHash),
            'confirmation_mode' => $confirmationMode,
            'four_eyes_required' => $effectiveFourEyes,
            'required_tariff_slot' => self::trimSafe($requiredTariffSlot),
            'required_tariff_feature' => $requiredTariffFeature !== null ? self::trimSafe($requiredTariffFeature) : null,
            'required_app_seat' => $requiredAppSeat !== null ? self::trimSafe($requiredAppSeat) : null,
            'required_permissions' => array_values($requiredPermissions),
            'epochs_at_create' => [
                'pol' => $epochsAtCreate['pol'],
                'rev' => $epochsAtCreate['rev'],
                'rol' => $epochsAtCreate['rol'],
                'seat' => $epochsAtCreate['seat'],
            ],
            'taint_escalated' => $taintEscalated,
            'status' => 'pending',
            'ttl_seconds' => $ttlSeconds,
            'created_at' => $now,
            'ttl_expires_at' => $expiresAt,
            'outcome' => null,
        ];

        ($this->gateSaver)($record);

        return [
            'resultType' => 'input_required',
            'method' => 'elicitation/create',
            'gate_id' => $gateId,
            'status' => 'pending',
            'awaiting_human_approval' => true,
            'tool_name' => $record['tool_name'],
            'entity_id' => $record['entity_id'],
            'expected_entity_version' => $expectedEntityVersion,
            'diff_preview' => $diffPreview,
            'payload_jcs_hash' => $payloadJcsHash,
            'host_scope_hash' => $record['host_scope_hash'],
            'confirmation_mode' => $confirmationMode,
            'four_eyes_required' => $effectiveFourEyes,
            'taint_escalated' => $taintEscalated,
            'ttl_seconds' => $ttlSeconds,
            'ttl_expires_at' => $expiresAt,
        ];
    }

    /**
     * Loads the full persisted gate record scoped to `(accountId, companyId, gateId)`.
     *
     * @return ?array<string, mixed>
     */
    #[\NoDiscard]
    public function loadGate(string $accountId, string $companyId, string $gateId): ?array
    {
        if ($this->gateLoader === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.confirmation_gate_store_unavailable',
                detail: 'ConfirmationGate loader port is not configured.',
                httpStatusOverride: 503,
            );
        }

        return ($this->gateLoader)(self::trimSafe($accountId), self::trimSafe($companyId), self::trimSafe($gateId));
    }

    /**
     * Returns boundary-free status view for `GetConfirmationStatusQuery` (`mcp_confirmation_status`).
     *
     * @return ?array{
     *   gate_id: string,
     *   status: string,
     *   remaining_ttl_seconds: int,
     *   tool_name: string,
     *   payload_jcs_hash: string,
     *   taint_escalated: bool,
     *   outcome: ?array<string, mixed>
     * }
     */
    #[\NoDiscard]
    public function getGateStatus(string $accountId, string $companyId, string $gateId): ?array
    {
        if ($this->clockUnix === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.confirmation_gate_store_unavailable',
                detail: 'ConfirmationGate clock port is not configured.',
                httpStatusOverride: 503,
            );
        }

        $gate = $this->loadGate($accountId, $companyId, $gateId);
        if ($gate === null) {
            return null;
        }

        $now = ($this->clockUnix)();
        $expiresAt = is_int($gate['ttl_expires_at'] ?? null) ? $gate['ttl_expires_at'] : 0;
        $remaining = max(0, $expiresAt - $now);
        $status = is_string($gate['status'] ?? null) ? $gate['status'] : 'pending';
        if ($status === 'pending' && $remaining === 0) {
            $status = 'expired';
        }

        /** @var ?array<string, mixed> $outcome */
        $outcome = is_array($gate['outcome'] ?? null) ? $gate['outcome'] : null;

        return [
            'gate_id' => (string) ($gate['gate_id'] ?? $gateId),
            'status' => $status,
            'remaining_ttl_seconds' => $remaining,
            'tool_name' => (string) ($gate['tool_name'] ?? ''),
            'payload_jcs_hash' => (string) ($gate['payload_jcs_hash'] ?? ''),
            'taint_escalated' => (bool) ($gate['taint_escalated'] ?? false),
            'outcome' => $outcome,
        ];
    }

    /**
     * Atomically captures the 24-hour (`86400s`) `at1:` idempotency lock before Wire Commit (`S01`/`S05`).
     */
    #[\NoDiscard]
    public function acquireIdempotencyLock(
        string $accountId,
        string $companyId,
        string $at1Key,
        string $gateId,
    ): bool {
        if ($this->idempotencyLockAcquirer === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.confirmation_lock_store_unavailable',
                detail: 'ConfirmationGate idempotency lock port is not configured.',
                httpStatusOverride: 503,
            );
        }

        if (preg_match(self::AT1_KEY_PATTERN, $at1Key) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.confirmation_idempotency_key_invalid',
                detail: 'ConfirmationGate idempotency key must match at1:<64-hex-sha256>.',
                httpStatusOverride: 422,
            );
        }

        return ($this->idempotencyLockAcquirer)(
            self::trimSafe($accountId),
            self::trimSafe($companyId),
            $at1Key,
            self::trimSafe($gateId),
            self::IDEMPOTENCY_LOCK_TTL_SECONDS,
        );
    }

    /**
     * Releases the `at1:` idempotency lock STRICTLY on `409 crm.occ_version_drift` (`S01`/`S05`).
     */
    public function releaseIdempotencyLock(
        string $accountId,
        string $companyId,
        string $at1Key,
        string $gateId,
        string $reason,
    ): void {
        if ($this->idempotencyLockReleaser === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.confirmation_lock_store_unavailable',
                detail: 'ConfirmationGate idempotency lock releaser port is not configured.',
                httpStatusOverride: 503,
            );
        }

        if ($reason !== 'crm.occ_version_drift') {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'ai.confirmation_lock_release_forbidden',
                detail: sprintf('S01/S05 Violation: at1: idempotency lock may only be released on crm.occ_version_drift; got "%s".', $reason),
                httpStatusOverride: 409,
            );
        }

        ($this->idempotencyLockReleaser)(
            self::trimSafe($accountId),
            self::trimSafe($companyId),
            $at1Key,
            self::trimSafe($gateId),
            $reason,
        );
    }

    /**
     * Verifies whether a submitted `at1:` approval ticket belongs to an approved gate for the exact scope, tool, and payload.
     *
     * @param array<string, mixed> $rawArguments
     */
    #[\NoDiscard]
    public function verifyApprovedTicket(
        string $accountId,
        string $companyId,
        string $gateId,
        string $toolName,
        array $rawArguments,
        string $submittedAt1Key,
    ): bool {
        $gate = $this->loadGate($accountId, $companyId, $gateId);
        if ($gate === null) {
            return false;
        }

        $status = (string) ($gate['status'] ?? '');
        $gateToolName = (string) ($gate['tool_name'] ?? '');
        $expectedHash = (string) ($gate['payload_jcs_hash'] ?? '');
        if ($status !== 'approved' || $expectedHash === '' || $gateToolName !== self::trimSafe($toolName)) {
            return false;
        }

        $entityId = is_string($gate['entity_id'] ?? null) ? $gate['entity_id'] : null;
        $rawVersion = $gate['expected_entity_version'] ?? null;
        $expectedEntityVersion = is_int($rawVersion)
            ? $rawVersion
            : (is_string($rawVersion) && preg_match('/\A-?[0-9]+\z/', $rawVersion) === 1 ? (int) $rawVersion : null);

        $recomputedHash = self::computePayloadJcsHash(
            accountId: $accountId,
            companyId: $companyId,
            tool: $toolName,
            args: $rawArguments,
            entityId: $entityId,
            expectedVersion: $expectedEntityVersion,
            jcs: $this->jcs,
        );

        return hash_equals($recomputedHash, $expectedHash)
            && hash_equals($expectedHash, $submittedAt1Key);
    }

    /**
     * @param array<string, mixed> $outcome
     */
    public function markApproved(
        string $accountId,
        string $companyId,
        string $gateId,
        string $approverActorId,
        string $journalEntryId,
        array $outcome,
    ): void {
        $this->updateGate($accountId, $companyId, $gateId, [
            'status' => 'approved',
            'approver_actor_id' => $approverActorId,
            'journal_entry_id' => $journalEntryId,
            'outcome' => $outcome,
        ]);
    }

    public function markRejected(
        string $accountId,
        string $companyId,
        string $gateId,
        string $approverActorId,
        string $reason,
        string $journalEntryId,
    ): void {
        $this->updateGate($accountId, $companyId, $gateId, [
            'status' => 'rejected',
            'approver_actor_id' => $approverActorId,
            'rejection_reason' => $reason,
            'journal_entry_id' => $journalEntryId,
        ]);
    }

    public function markExpired(string $accountId, string $companyId, string $gateId): void
    {
        $this->updateGate($accountId, $companyId, $gateId, ['status' => 'expired']);
    }

    public function markVersionDrift(string $accountId, string $companyId, string $gateId): void
    {
        $this->updateGate($accountId, $companyId, $gateId, [
            'status' => 'version_drift_recreate_required',
        ]);
    }

    public function markInvalidatedEpochDrift(string $accountId, string $companyId, string $gateId): void
    {
        $this->updateGate($accountId, $companyId, $gateId, [
            'status' => 'invalidated_epoch_drift',
        ]);
    }

    #[\NoDiscard]
    public function invalidateStaleScopeGates(string $accountId, string $companyId, string $staleHostScopeHash): int
    {
        if ($this->staleScopeInvalidator === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.confirmation_gate_store_unavailable',
                detail: 'ConfirmationGate stale scope invalidator port is not configured.',
                httpStatusOverride: 503,
            );
        }

        return ($this->staleScopeInvalidator)(
            self::trimSafe($accountId),
            self::trimSafe($companyId),
            self::trimSafe($staleHostScopeHash),
        );
    }

    // --- Legacy AgenTools ToolCommand compatibility surface ---

    public function required(ToolCommand $command): bool
    {
        $tool = $command->tool;

        return $command->target->records > 5 || $tool->confirmationRequired || $tool->risk->crossesTrustBoundary()
            || $tool->risk === ToolRisk::MutateReversible;
    }

    /** @return array<string, mixed> */
    public function prepare(ToolCommand $command, ToolHandler $handler): array
    {
        if ($this->store === null || $this->fingerprints === null || $this->cipher === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.confirmation_legacy_store_unavailable',
                detail: 'Legacy ConfirmationStore ports are not bound on this ConfirmationGate instance.',
                httpStatusOverride: 503,
            );
        }

        $this->fingerprints->assertKey($command->operationId);
        $run = $command->run;
        $scope = $run->initiator;
        $id = UuidV7::generate();
        $version = $handler->version($command);
        if ($version < 0) {
            throw new RuntimeFailure(409, 'occ_version_drift');
        }
        $fingerprint = $this->fingerprints->of($run, $command->tool, $command->arguments);
        $sealed = $this->cipher->seal(
            $scope,
            'preview',
            $id.'|'.$fingerprint,
            json_encode($command->arguments, JSON_THROW_ON_ERROR),
        );
        $preview = $this->store->prepare($scope, new ToolPreview(
            $id,
            $run->runId,
            $run->sessionId,
            $command->tool->name,
            $command->tool->contractHash,
            $command->tool->capability,
            $command->operationId,
            $fingerprint,
            $command->target,
            $version,
            $scope->actor(),
            $scope->role(),
            $scope->policyEpoch,
            $scope->tariffEpoch,
            $sealed->encode(),
        ));

        return ['structuredContent' => [
            'status' => $preview->status,
            'preview_id' => $preview->id,
            'tool' => $preview->tool,
            'args_fingerprint' => $preview->fingerprint,
            'expected_entity_version' => $preview->expectedVersion,
            'ttl_seconds' => self::MAX_TTL_SECONDS,
        ]];
    }

    public function arguments(ToolPreview $preview, ToolCommand $command): stdClass
    {
        if ($this->fingerprints === null || $this->cipher === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.confirmation_legacy_store_unavailable',
                detail: 'Legacy ConfirmationStore ports are not bound on this ConfirmationGate instance.',
                httpStatusOverride: 503,
            );
        }

        $plain = $this->cipher->open(
            $command->run->initiator,
            'preview',
            $preview->id.'|'.$preview->fingerprint,
            SealedPayload::decode($preview->sealed),
        );

        return $this->fingerprints->parse($plain);
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function updateGate(string $accountId, string $companyId, string $gateId, array $changes): void
    {
        if ($this->gateUpdater === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'ai.confirmation_gate_store_unavailable',
                detail: 'ConfirmationGate updater port is not configured.',
                httpStatusOverride: 503,
            );
        }

        ($this->gateUpdater)(
            self::trimSafe($accountId),
            self::trimSafe($companyId),
            self::trimSafe($gateId),
            $changes,
        );
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private static function sanitizeArgsRecursive(array $values): array
    {
        $sanitized = [];
        foreach ($values as $key => $value) {
            $cleanKey = is_string($key) ? self::trimSafe($key) : $key;
            if (is_string($value)) {
                $sanitized[$cleanKey] = self::trimSafe($value);
            } elseif (is_array($value)) {
                $sanitized[$cleanKey] = self::sanitizeArgsRecursive($value);
            } else {
                $sanitized[$cleanKey] = $value;
            }
        }

        return $sanitized;
    }

    private static function assertLexicalJsonSafe(string $rawJson): void
    {
        try {
            $_ = StreamingJsonLexer::scan($rawJson, zeroFloat: true);
        } catch (DuplicateJsonKeyException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.duplicate_json_key',
                detail: 'S02 Violation: duplicate JSON key rejected before RFC 8785 JCS canonicalization.',
                httpStatusOverride: 400,
                previous: $exception,
            );
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.confirmation_payload_invalid',
                detail: 'ConfirmationGate raw JSON failed strict lexical validation: '.$exception->getMessage(),
                httpStatusOverride: 422,
                previous: $exception,
            );
        }
    }
}
