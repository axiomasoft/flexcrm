<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure\Persistence;

use Closure;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Modules\Projects\Domain\Entities\Project;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectMember;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class PgProjectRepository implements ProjectRepository
{
    private JcsCanonicalizer $jcs;

    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
        ?JcsCanonicalizer $jcs = null,
    ) {
        $this->jcs = $jcs ?? new JcsCanonicalizer();
    }

    public function createWithOutbox(
        Project $project,
        ProjectMember $ownerMember,
        string $accountId,
        string $operationId,
        string $idempotencyKey,
        array $outboxPayload,
        ?string $traceparent = null,
    ): Project {
        $conn = $this->connection();

        $work = function (ConnectionInterface $tx) use (
            $project,
            $ownerMember,
            $accountId,
            $operationId,
            $idempotencyKey,
            $outboxPayload,
            $traceparent,
        ): Project {
            $featuresJson = json_encode($project->features === [] ? (object) [] : $project->features, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $scrumJson = json_encode($project->scrumConfig === [] ? (object) [] : $project->scrumConfig, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $customJson = json_encode($project->customFields === [] ? (object) [] : $project->customFields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $row = $tx->selectOne(
                'INSERT INTO projects.projects (
                    id, company_id, code, title, kind, visibility, status,
                    features, scrum_config, custom_fields,
                    drive_id, chat_space_id, feed_group_id,
                    provisioning_state, acl_epoch, version, owner_user_id
                ) VALUES (
                    ?::uuid, ?::uuid, ?, ?, ?, ?, ?,
                    ?::jsonb, ?::jsonb, ?::jsonb,
                    ?::uuid, ?::uuid, ?::uuid,
                    ?, ?, ?, ?::uuid
                ) RETURNING *',
                [
                    $project->id,
                    $project->companyId,
                    $project->code,
                    $project->title,
                    $project->kind,
                    $project->visibility,
                    $project->status,
                    $featuresJson,
                    $scrumJson,
                    $customJson,
                    $project->driveId,
                    $project->chatSpaceId,
                    $project->feedGroupId,
                    $project->provisioningState,
                    $project->aclEpoch,
                    $project->version,
                    $project->ownerUserId,
                ],
                false,
            );

            $tx->statement(
                'INSERT INTO projects.project_members (
                    id, project_id, company_id, user_id, project_role, guest_scope, required_app_seat
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?
                ) ON CONFLICT (project_id, user_id) DO UPDATE
                    SET project_role = EXCLUDED.project_role,
                        guest_scope = EXCLUDED.guest_scope,
                        required_app_seat = EXCLUDED.required_app_seat',
                [
                    $ownerMember->id,
                    $ownerMember->projectId,
                    $ownerMember->companyId,
                    $ownerMember->userId,
                    $ownerMember->projectRole,
                    $ownerMember->guestScope,
                    $ownerMember->requiredAppSeat,
                ],
            );

            $this->insertOutboxRow(
                tx: $tx,
                accountId: $accountId,
                companyId: $project->companyId,
                projectId: $project->id,
                eventType: 'ensure_project_spaces',
                operationId: $operationId,
                idempotencyKey: $idempotencyKey,
                orderingSeq: 1,
                payload: $outboxPayload + ['children' => [
                    'files' => UuidV7::generate(), 'messenger' => UuidV7::generate(), 'feed' => UuidV7::generate(),
                ]],
                traceparent: $traceparent,
            );

            return $row !== null ? $this->hydrateProject($row) : $project;
        };

        return TransactionState::isOpen($conn)
            ? $work($conn)
            : $conn->transaction(static fn (ConnectionInterface $tx): Project => $work($tx));
    }

    #[\NoDiscard]
    public function findById(string $projectId): ?Project
    {
        $row = $this->connection()->selectOne(
            'SELECT * FROM projects.projects WHERE id = ?::uuid LIMIT 1',
            [$projectId],
        );

        return $row !== null ? $this->hydrateProject($row) : null;
    }

    /**
     * @param list<string> $companyIds
     */
    #[\NoDiscard]
    public function listVisible(?string $status = null, ?string $kind = null, int $limit = 50, ?string $afterId = null, array $companyIds = []): array
    {
        $clampedLimit = max(1, min(50, $limit));
        $companyIds = $this->visibleCompanyIds($companyIds);
        if ($companyIds === []) {
            return [];
        }

        // Equality on company_id uses idx_projects_company_status and stops each company at LIMIT.
        // Ordering only by id walks the primary key across other companies before LIMIT.
        $rows = $this->connection()->select(
            'SELECT p.*
             FROM unnest(?::uuid[]) AS scope(company_id)
             JOIN LATERAL (
                 SELECT *
                 FROM projects.projects
                 WHERE company_id = scope.company_id
                   AND (?::text IS NULL OR status = ?::text)
                   AND (?::text IS NULL OR kind = ?::text)
                   AND (?::uuid IS NULL OR id > ?::uuid)
                 ORDER BY id ASC
                 LIMIT ?
             ) p ON true
             ORDER BY p.id ASC
             LIMIT ?',
            [
                '{'.implode(',', $companyIds).'}',
                $status,
                $status,
                $kind,
                $kind,
                $afterId,
                $afterId,
                $clampedLimit,
                $clampedLimit,
            ],
        );

        $projects = [];
        foreach ($rows as $row) {
            $projects[] = $this->hydrateProject($row);
        }

        return $projects;
    }

    public function updateWithOutbox(
        Project $updated,
        int $expectedVersion,
        string $accountId,
        string $operationId,
        string $idempotencyKey,
        string $eventType,
        array $outboxPayload,
        ?string $traceparent = null,
    ): Project {
        $conn = $this->connection();

        $work = function (ConnectionInterface $tx) use (
            $updated,
            $expectedVersion,
            $accountId,
            $operationId,
            $idempotencyKey,
            $eventType,
            $outboxPayload,
            $traceparent,
        ): Project {
            $featuresJson = json_encode($updated->features === [] ? (object) [] : $updated->features, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $scrumJson = json_encode($updated->scrumConfig === [] ? (object) [] : $updated->scrumConfig, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $customJson = json_encode($updated->customFields === [] ? (object) [] : $updated->customFields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $row = $tx->selectOne(
                'UPDATE projects.projects
                 SET title = ?,
                     visibility = ?,
                     status = ?,
                     features = ?::jsonb,
                     scrum_config = ?::jsonb,
                     custom_fields = ?::jsonb,
                     version = ?,
                     updated_at = pg_catalog.clock_timestamp()
                 WHERE id = ?::uuid
                   AND version = ?
                   AND NOT EXISTS (
                       SELECT 1 FROM projects.outbox_events AS e
                        WHERE e.company_id = projects.projects.company_id AND e.project_id = projects.projects.id
                          AND e.event_type IN (\'ensure_project_spaces\', \'project_write_fence\')
                   )
                 RETURNING *',
                [
                    $updated->title,
                    $updated->visibility,
                    $updated->status,
                    $featuresJson,
                    $scrumJson,
                    $customJson,
                    $updated->version,
                    $updated->id,
                    $expectedVersion,
                ],
                false,
            );

            if ($row === null) {
                throw new DomainProblem(
                    ProblemCategory::Conflict,
                    'projects.version_conflict_or_locked',
                    'Project version conflict or mutation blocked by legal_hold RLS.',
                    context: ['project_id' => $updated->id, 'expected_version' => $expectedVersion],
                );
            }

            $hydrated = $this->hydrateProject($row);
            $this->insertOutboxRow(
                tx: $tx,
                accountId: $accountId,
                companyId: $hydrated->companyId,
                projectId: $hydrated->id,
                eventType: $eventType,
                operationId: $operationId,
                idempotencyKey: $idempotencyKey,
                orderingSeq: $hydrated->version,
                payload: $outboxPayload,
                traceparent: $traceparent,
            );

            return $hydrated;
        };

        return TransactionState::isOpen($conn)
            ? $work($conn)
            : $conn->transaction(static fn (ConnectionInterface $tx): Project => $work($tx));
    }

    public function bumpAclEpochWithOutbox(
        string $projectId,
        string $accountId,
        string $operationId,
        string $idempotencyKey,
        string $eventType,
        callable $payloadBuilder,
        ?string $traceparent = null,
        ?callable $inTxMutation = null,
    ): Project {
        $conn = $this->connection();

        $work = function (ConnectionInterface $tx) use (
            $projectId,
            $accountId,
            $operationId,
            $idempotencyKey,
            $eventType,
            $payloadBuilder,
            $traceparent,
            $inTxMutation,
        ): Project {
            $row = $tx->selectOne(
                'UPDATE projects.projects
                 SET acl_epoch = acl_epoch + 1,
                     version = version + 1,
                     updated_at = pg_catalog.clock_timestamp()
                 WHERE id = ?::uuid
                   AND NOT EXISTS (
                       SELECT 1 FROM projects.outbox_events AS e
                        WHERE e.company_id = projects.projects.company_id AND e.project_id = projects.projects.id
                          AND e.event_type IN (\'ensure_project_spaces\', \'project_write_fence\')
                   )
                 RETURNING *',
                [$projectId],
                false,
            );

            if ($row === null) {
                throw new DomainProblem(
                    ProblemCategory::Conflict,
                    'projects.acl_epoch_bump_rejected',
                    'Project not found or mutation blocked by legal_hold RLS.',
                    context: ['project_id' => $projectId],
                );
            }

            if ($inTxMutation !== null) {
                $inTxMutation();
            }

            $hydrated = $this->hydrateProject($row);
            $payload = $payloadBuilder($hydrated->aclEpoch);

            $this->insertOutboxRow(
                tx: $tx,
                accountId: $accountId,
                companyId: $hydrated->companyId,
                projectId: $hydrated->id,
                eventType: $eventType,
                operationId: $operationId,
                idempotencyKey: $idempotencyKey,
                orderingSeq: $hydrated->aclEpoch,
                payload: $payload,
                traceparent: $traceparent,
            );

            return $hydrated;
        };

        return TransactionState::isOpen($conn)
            ? $work($conn)
            : $conn->transaction(static fn (ConnectionInterface $tx): Project => $work($tx));
    }

    public function markProvisioningState(string $projectId, string $provisioningState): void
    {
        if ($provisioningState === 'ready') {
            throw new DomainProblem(ProblemCategory::Conflict, 'projects.lease_required', 'Ready requires a fenced receipt.');
        }
        $affected = $this->connection()->affectingStatement(
            'UPDATE projects.projects
             SET provisioning_state = ?,
                 updated_at = pg_catalog.clock_timestamp()
             WHERE id = ?::uuid',
            [$provisioningState, $projectId],
        );

        if ($affected === 0) {
            throw new DomainProblem(
                ProblemCategory::NotFound,
                'projects.project_not_found',
                'Cannot update provisioning_state: project not found or blocked by RLS.',
                context: ['project_id' => $projectId],
            );
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function insertOutboxRow(
        ConnectionInterface $tx,
        string $accountId,
        string $companyId,
        string $projectId,
        string $eventType,
        string $operationId,
        string $idempotencyKey,
        int $orderingSeq,
        array $payload,
        ?string $traceparent,
    ): void {
        $rawJson = json_encode($payload === [] ? (object) [] : $payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $canonical = $this->jcs->canonicalize($rawJson, true);
        $digest = JcsDigest::ofCanonical($canonical)->value;

        $tx->statement(
            'INSERT INTO projects.outbox_events (
                id, account_id, company_id, project_id, event_type,
                operation_id, idempotency_key, ordering_seq,
                payload_jcs, payload_digest, state, published_at, traceparent
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?,
                ?::uuid, ?, ?,
                ?::jsonb, ?, ?, CASE WHEN ? THEN clock_timestamp() ELSE NULL END, ?
            )',
            [
                UuidV7::generate(),
                $accountId,
                $companyId,
                $projectId,
                $eventType,
                $operationId,
                $idempotencyKey,
                max(1, $orderingSeq),
                $canonical,
                $digest,
                // A manual retry is complete when TX1 reschedules the original durable operation.
                $eventType === 'projects.provisioning.retry' ? 'published' : 'pending',
                $eventType === 'projects.provisioning.retry',
                $traceparent,
            ],
        );
    }

    private function hydrateProject(mixed $row): Project
    {
        $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);

        return new Project(
            id: (string) ($data['id'] ?? ''),
            companyId: (string) ($data['company_id'] ?? ''),
            code: (string) ($data['code'] ?? ''),
            title: (string) ($data['title'] ?? ''),
            kind: (string) ($data['kind'] ?? 'project'),
            visibility: (string) ($data['visibility'] ?? 'private'),
            status: (string) ($data['status'] ?? 'active'),
            driveId: (string) ($data['drive_id'] ?? ''),
            chatSpaceId: (string) ($data['chat_space_id'] ?? ''),
            feedGroupId: (string) ($data['feed_group_id'] ?? ''),
            provisioningState: (string) ($data['provisioning_state'] ?? 'provisioning'),
            aclEpoch: (int) ($data['acl_epoch'] ?? 1),
            version: (int) ($data['version'] ?? 1),
            ownerUserId: (string) ($data['owner_user_id'] ?? ''),
            features: $this->decodeJsonMap($data['features'] ?? null),
            scrumConfig: $this->decodeJsonMap($data['scrum_config'] ?? null),
            customFields: $this->decodeJsonMap($data['custom_fields'] ?? null),
            createdAt: (string) ($data['created_at'] ?? ''),
            updatedAt: (string) ($data['updated_at'] ?? ''),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonMap(mixed $raw): array
    {
        if (is_array($raw)) {
            /** @var array<string, mixed> $raw */
            return $raw;
        }
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                /** @var array<string, mixed> $decoded */
                return $decoded;
            }
        }

        return [];
    }

    /**
     * @param list<mixed> $companyIds
     * @return list<string>
     */
    private function visibleCompanyIds(array $companyIds): array
    {
        $ids = [];
        foreach ($companyIds as $companyId) {
            if (! is_string($companyId)) {
                continue;
            }
            $companyId = strtolower(trim($companyId));
            if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $companyId) !== 1) {
                continue;
            }
            $ids[$companyId] = true;
        }

        return array_keys($ids);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
