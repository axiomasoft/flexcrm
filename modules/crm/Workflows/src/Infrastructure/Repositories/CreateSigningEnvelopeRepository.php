<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Repositories;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Application\Dtos\CreateSigningEnvelopeInput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use Illuminate\Database\ConnectionInterface;

final readonly class CreateSigningEnvelopeRepository
{
    public const string ENVELOPE_OPERATION = 'workflows.signing.envelopes.create';
    public const string PROFILE_OPERATION = 'workflows.signing.profiles.create';

    public function __construct(
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    /**
     * @return array{envelopeRef: string, state: 'draft', version: int, legalEntityRef: string}
     */
    #[\NoDiscard]
    public function createEnvelope(
        ConnectionInterface $db,
        string $companyId,
        string $actorId,
        string $idempotencyKey,
        CreateSigningEnvelopeInput $input,
    ): array {
        $canonical = $input->canonicalPayload();
        $digestHex = hash('sha256', $this->jcs->canonicalizeValue($canonical, zeroFloat: true));

        $replay = $this->fence($db, self::ENVELOPE_OPERATION, $idempotencyKey, $digestHex, $actorId);
        if ($replay !== null) {
            return $replay;
        }

        // Confirm legal entity belongs to the active company.
        $legalEntityOk = $db->table('org.companies')
            ->where('id', $canonical['legalEntityRef'])
            ->whereNull('deleted_at')
            ->where('id', $companyId)
            ->exists();
        if (!$legalEntityOk) {
            throw WorkflowsProblems::fromCode('legal_entity_not_verified', 403, 'Legal entity is not verified for this company.');
        }

        // Confirm workflow instance belongs to the active company.
        $instanceExists = $db->table('workflows.instances')
            ->where('company_id', $companyId)
            ->where('id', $canonical['workflowInstanceId'])
            ->lock('FOR SHARE NOWAIT')
            ->exists();
        if (!$instanceExists) {
            throw WorkflowsProblems::fromCode('workflow_instance_not_found', 404, 'Workflow instance not found.');
        }

        $operationId = self::deterministicOperationUuid($companyId, $idempotencyKey);
        $envelopeId = UuidV7::generate();

        $db->statement(
            <<<'SQL'
            INSERT INTO workflows.signing_envelopes (
                company_id, id, instance_id, route_version, legal_entity_ref,
                subject_type, subject_id, node_id, revision_kind, revision_id,
                digest, supersedes_id, operation_id
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid,
                ?, ?::uuid, ?::uuid, ?, ?::uuid,
                decode(?, 'hex'), ?::uuid, ?::uuid
            )
            SQL,
            [
                $companyId,
                $envelopeId,
                $canonical['workflowInstanceId'],
                $canonical['routeVersion'],
                $canonical['legalEntityRef'],
                $canonical['subjectRef']['kind'],
                $canonical['subjectRef']['id'],
                $canonical['nodeId'],
                $canonical['revisionKind'],
                $canonical['revisionRef'],
                $canonical['digest'],
                $canonical['supersedesId'],
                $operationId,
            ],
        );

        foreach ($canonical['parties'] as $party) {
            $db->table('workflows.signing_parties')->insert([
                'company_id' => $companyId,
                'id' => UuidV7::generate(),
                'envelope_id' => $envelopeId,
                'ordinal' => $party['ordinal'],
                'identity_ref' => $party['identityRef'],
                'authority_ref' => $party['authorityRef'],
                'required' => $party['required'],
            ]);
        }

        $result = [
            'envelopeRef' => $envelopeId,
            'state' => 'draft',
            'version' => 1,
            'legalEntityRef' => $canonical['legalEntityRef'],
        ];
        $this->storeReceipt($db, self::ENVELOPE_OPERATION, $idempotencyKey, $digestHex, $actorId, 201, $result);

        return $result;
    }

    /**
     * @return array{items: list<array{profileRef: string, legalEntityRef: string, provider: string, providerScopeKey: string, profileVersion: int, validFrom: string, retiredAt: ?string}>, nextCursor: ?string}
     */
    #[\NoDiscard]
    public function listProfiles(
        ConnectionInterface $db,
        string $accountId,
        string $companyId,
        string $actorId,
        string $activeRoleId,
        ?string $legalEntityRef,
        ?string $provider,
        ?string $state,
        ?string $afterValidFrom,
        ?string $afterId,
        int $limit,
    ): array {
        $bounded = max(1, min(50, $limit));
        $query = $db->table('workflows.signing_profiles')
            ->where('company_id', $companyId);
        if ($legalEntityRef !== null) {
            $query->where('legal_entity_ref', strtolower($legalEntityRef));
        }
        if ($provider !== null) {
            $query->where('provider', $provider);
        }
        if ($state === 'active') {
            $query->whereNull('retired_at');
        } elseif ($state === 'retired') {
            $query->whereNotNull('retired_at');
        }
        if ($afterValidFrom !== null && $afterId !== null) {
            $query->whereRaw('(valid_from, id) < (?::timestamptz, ?::uuid)', [$afterValidFrom, $afterId]);
        }

        // Never select config_ref (column-level privilege also excludes it for crm_core_runtime).
        $rows = $query
            ->select([
                'id',
                'legal_entity_ref',
                'provider',
                'provider_scope_key',
                'profile_version',
                'valid_from',
                'retired_at',
            ])
            ->orderByDesc('valid_from')
            ->orderByDesc('id')
            ->limit($bounded + 1)
            ->get();

        $hasMore = $rows->count() > $bounded;
        $slice = $hasMore ? $rows->slice(0, $bounded) : $rows;
        $items = [];
        $last = null;
        foreach ($slice as $row) {
            $items[] = [
                'profileRef' => (string) $row->id,
                'legalEntityRef' => (string) $row->legal_entity_ref,
                'provider' => (string) $row->provider,
                'providerScopeKey' => (string) $row->provider_scope_key,
                'profileVersion' => (int) $row->profile_version,
                'validFrom' => (string) $row->valid_from,
                'retiredAt' => $row->retired_at !== null ? (string) $row->retired_at : null,
            ];
            $last = $row;
        }

        return [
            'items' => $items,
            'nextCursor' => $hasMore && $last !== null
                ? rtrim(strtr(base64_encode(json_encode([
                    't' => $accountId,
                    'c' => $companyId,
                    'a' => $actorId,
                    'r' => $activeRoleId,
                    'v' => (string) $last->valid_from,
                    'i' => (string) $last->id,
                ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=')
                : null,
        ];
    }

    /**
     * @return array{profileRef: string, legalEntityRef: string, provider: string, profileVersion: int}
     */
    #[\NoDiscard]
    public function createSimulatorProfile(
        ConnectionInterface $db,
        string $companyId,
        string $actorId,
        string $idempotencyKey,
        string $legalEntityRef,
        string $provider,
        string $simulatorScenario,
        string $validFrom,
        int $expectedVersion,
    ): array {
        $legalEntityRef = strtolower($legalEntityRef);
        $canonical = [
            'legalEntityRef' => $legalEntityRef,
            'provider' => $provider,
            'simulatorScenario' => $simulatorScenario,
            'validFrom' => $validFrom,
            'expectedVersion' => $expectedVersion,
        ];
        $digestHex = hash('sha256', $this->jcs->canonicalizeValue($canonical, zeroFloat: true));

        $replay = $this->fence($db, self::PROFILE_OPERATION, $idempotencyKey, $digestHex, $actorId);
        if ($replay !== null) {
            return $replay;
        }

        $legalEntityOk = $db->table('org.companies')
            ->where('id', $legalEntityRef)
            ->whereNull('deleted_at')
            ->where('id', $companyId)
            ->exists();
        if (!$legalEntityOk) {
            throw WorkflowsProblems::fromCode('legal_entity_not_verified', 403, 'Legal entity is not verified for this company.');
        }

        if ($db->scalar(
            'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
            ['workflows:signing_profile:'.$companyId.':'.$legalEntityRef.':'.$provider],
            false,
        ) !== true) {
            throw WorkflowsProblems::fromCode('command_in_progress', 409, 'Another profile update is in progress.');
        }

        $latest = (int) ($db->table('workflows.signing_profiles')
            ->where('company_id', $companyId)
            ->where('legal_entity_ref', $legalEntityRef)
            ->where('provider', $provider)
            ->max('profile_version') ?? 0);
        if ($latest !== $expectedVersion) {
            throw WorkflowsProblems::fromCode('version_conflict', 409, 'Signing profile version conflict.');
        }

        $profileId = UuidV7::generate();
        $nextVersion = $latest + 1;
        $scopeKey = 'simulator:'.$simulatorScenario;
        if (strlen($scopeKey) > 128) {
            throw WorkflowsProblems::fromCode('validation_failed', 422, 'Simulator scenario exceeds maximum scope key length.');
        }

        $db->table('workflows.signing_profiles')->insert([
            'company_id' => $companyId,
            'id' => $profileId,
            'legal_entity_ref' => $legalEntityRef,
            'provider' => $provider,
            'provider_scope_key' => $scopeKey,
            'profile_version' => $nextVersion,
            'config_ref' => UuidV7::generate(),
            'valid_from' => $validFrom,
        ]);

        $result = [
            'profileRef' => $profileId,
            'legalEntityRef' => $legalEntityRef,
            'provider' => $provider,
            'profileVersion' => $nextVersion,
        ];
        $this->storeReceipt($db, self::PROFILE_OPERATION, $idempotencyKey, $digestHex, $actorId, 201, $result);

        return $result;
    }

    /** @return array<string, mixed>|null */
    private function fence(
        ConnectionInterface $db,
        string $operation,
        string $idempotencyKey,
        string $digestHex,
        string $principalId,
    ): ?array {
        try {
            $row = $db->selectOne(
                "SELECT * FROM integration.fence_operation_v1(?, ?, decode(?, 'hex'), ?::uuid)",
                [$operation, $idempotencyKey, $digestHex, $principalId],
                false,
            );

            return match ($row?->outcome) {
                'fresh' => null,
                'busy' => throw WorkflowsProblems::fromCode('command_in_progress', 409, 'Retry the signing operation.'),
                'mismatch' => throw WorkflowsProblems::fromCode('idempotency_conflict', 409, 'Idempotency key belongs to a different payload.'),
                'replay' => json_decode((string) $row->body, true, flags: JSON_THROW_ON_ERROR),
                default => throw WorkflowsProblems::fromCode('idempotency_unavailable', 503, 'Operation fence returned an unknown outcome.'),
            };
        } catch (DomainProblem $error) {
            throw match ($error->errorCode) {
                'protocol.idempotency_payload_mismatch' => WorkflowsProblems::fromCode('idempotency_conflict', 409, 'Idempotency key belongs to a different payload.'),
                'protocol.command_in_progress' => WorkflowsProblems::fromCode('command_in_progress', 409, 'Retry the signing operation.'),
                default => $error,
            };
        }
    }

    /** @param array<string, mixed> $body */
    private function storeReceipt(
        ConnectionInterface $db,
        string $operation,
        string $idempotencyKey,
        string $digestHex,
        string $principalId,
        int $status,
        array $body,
    ): void {
        $db->selectOne(
            "SELECT integration.store_operation_v1(?, ?, decode(?, 'hex'), ?::uuid, ?::smallint, ?::jsonb)",
            [
                $operation,
                $idempotencyKey,
                substr(JcsDigest::PREFIX.$digestHex, strlen(JcsDigest::PREFIX)),
                $principalId,
                $status,
                json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ],
            false,
        );
    }

    private static function deterministicOperationUuid(string $companyId, string $idempotencyKey): string
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $idempotencyKey) === 1) {
            return strtolower($idempotencyKey);
        }
        $bytes = substr(hash('sha256', 'workflows.signing.envelope:'.$companyId.':'.$idempotencyKey, true), 0, 16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x50);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }
}
