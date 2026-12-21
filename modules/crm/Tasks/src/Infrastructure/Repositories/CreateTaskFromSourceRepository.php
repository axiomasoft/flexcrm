<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Repositories;

use App\Operations\OperationReceiptStore;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\{JcsCanonicalizer, JcsDigest};
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\Operations\OperationResultEnvelope;
use FlexChassis\Wire\Client\{WireClient, WireDeadlineBudget};
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\{WireError, WireOperation, WireOutcome, WireProtocol};
use FlexCrm\Modules\Access\Contracts\{AccessPipeline, PreparedAuthorization};
use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskFromSourceInput;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Infrastructure\Wire\ReadSceneSourceClient;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\Connection;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final readonly class CreateTaskFromSourceRepository
{
    private const string CREATE = 'tasks.task.create_from_source';
    public const string REFERENCE = 'messenger.channels.read_message_reference';
    public const string PATH = '/internal/v1/messenger/read-message-reference';

    public function __construct(
        private ScopedDatabasePort $db,
        private AccessPipeline $access,
        private OperationReceiptStore $receipts,
        private JcsCanonicalizer $jcs,
        private WireClient $client,
        private WireProtocol $wire,
    ) {}

    public function digest(CreateTaskFromSourceInput $input): string
    {
        return JcsDigest::ofCanonical($this->jcs->canonicalizeValue((array) $input))->value;
    }

    public function assertScope(PreparedAuthorization $grant, OperationContext $ctx): void
    {
        $scope = $this->db->scope();
        if ($scope->scopeMode !== ScopeMode::Scoped || $ctx->companyMode !== $scope->scopeMode->value || !$scope->verifyBinding || !$scope->binding
            || $scope->actorId !== $grant->actorId || $scope->accountId !== $grant->accountId
            || $scope->scopeId !== $grant->companyId || $scope->activeRoleId !== $grant->activeRoleId
            || $grant->staleEntitlements || $ctx->accountId->value !== $grant->accountId
            || $ctx->activeCompanyId?->value !== $grant->companyId || $ctx->actorUserId->value !== $grant->actorId
            || $ctx->activeRoleId?->value !== $grant->activeRoleId || $ctx->policyEpoch !== $grant->policyEpoch) {
            throw TaskRuleViolation::denied('authorization_denied', 'Task authorization changed.');
        }
        if ($ctx->isExpired(hrtime(true))) {
            throw WireDeadlineBudget::exceeded();
        }
    }

    public function replay(Connection $db, PreparedAuthorization $grant, OperationContext $ctx, string $digest): ?OperationResultEnvelope
    {
        $this->assertScope($grant, $ctx);
        try {
            return $this->receipts->fence($db, self::CREATE, $ctx->idempotencyKey, $digest, $grant->principalId);
        } catch (DomainProblem $error) {
            throw match ($error->errorCode) {
                'protocol.idempotency_payload_mismatch' => TaskRuleViolation::conflict('idempotency_conflict', 'This key belongs to a different request.'),
                'protocol.command_in_progress' => TaskRuleViolation::conflict('command_in_progress', 'Retry the task operation.', true),
                default => $error,
            };
        }
    }

    public function store(Connection $db, PreparedAuthorization $grant, OperationContext $ctx, string $digest, array $source, array $body): void
    {
        $isCanvas = ($source['kind'] ?? null) === 'canvas';
        $db->table('tasks.task_origins')->insert([
            'company_id' => $grant->companyId,
            'task_id' => $body['id'],
            'creator_id' => $grant->actorId,
            'operation_id' => $ctx->operationId->value,
            'kind' => $isCanvas ? 'canvas' : 'message',
            'source_space' => $isCanvas ? 'canvas' : $source['space'],
            'container_id' => $isCanvas ? $source['nodeId'] : $source['channelId'],
            'item_id' => $isCanvas ? $source['objectId'] : $source['messageId'],
        ]);
        $this->receipts->store($db, self::CREATE, $ctx->idempotencyKey, $digest, $grant->principalId, new OperationResultEnvelope(201, $body));
    }

    public function source(string $company, string $task): ?array
    {
        $row = $this->db->connection()->table('tasks.task_origins')
            ->where(['company_id' => $company, 'task_id' => $task])
            ->whereIn('kind', ['message', 'canvas'])
            ->first(['kind', 'source_space', 'container_id', 'item_id']);

        if (!$row) {
            return null;
        }
        if ($row->kind === 'canvas') {
            return ['kind' => 'canvas', 'nodeId' => $row->container_id, 'objectId' => $row->item_id];
        }

        return ['kind' => 'message', 'space' => $row->source_space, 'channelId' => $row->container_id, 'messageId' => $row->item_id];
    }

    /** @return list<object> */
    public function links(string $company, array $source, ?array $after): array
    {
        return $this->db->connection()->table('tasks.task_origins')->where([
            'company_id' => $company, 'kind' => 'message', 'source_space' => $source['space'],
            'container_id' => $source['channelId'], 'item_id' => $source['messageId'],
        ])->when($after !== null, fn ($query) => $query->whereRaw('(created_at, id) > (?, ?)', [$after['createdAt'], $after['id']]))
            ->orderBy('created_at')->orderBy('id')->limit(11)->get(['id', 'task_id', 'created_at'])->all();
    }

    /** The caller revalidates the same grant in TX1, while this short monotonic budget still has time. */
    public function confirm(PreparedAuthorization $grant, OperationContext $ctx, array $source, WireDeadlineBudget $budget): array
    {
        if (($source['kind'] ?? null) === 'canvas') {
            $scope = $this->access->execute($grant, function () use ($grant, $ctx) {
                $this->assertScope($grant, $ctx);

                return $this->db->scope();
            });
            $sceneClient = new ReadSceneSourceClient($this->client, $this->wire);

            return $sceneClient->confirm($scope, $grant, $ctx, $source, $budget);
        }

        $read = $this->access->prepare('messenger.channel.read', [], feature: 'comms.messenger.enabled',
            resource: ['company_id' => $grant->companyId]);
        $scope = $this->access->execute($read, function () use ($read, $grant, $ctx) {
            $this->assertScope($read, $ctx);
            if ($read->dataScope !== 'company' || $read->condition || $read->stageScope
                || $read->accessEpoch !== $grant->accessEpoch || $read->roleRevision !== $grant->roleRevision
                || $read->assignmentId !== $grant->assignmentId || $read->sessionId !== $grant->sessionId
                || $read->orgScopeEpoch !== $grant->orgScopeEpoch || $read->hierarchyEpoch !== $grant->hierarchyEpoch) {
                throw TaskRuleViolation::denied('authorization_denied', 'Message permission changed.');
            }

            return $this->db->scope();
        });
        $identity = WireContext::fromClaims([
            'issuer_cell' => 'crm', 'audience_cell' => 'messenger', 'account_id' => $scope->accountId,
            'incarnation' => $scope->incarnation, 'company_id' => $scope->scopeId, 'company_mode' => $scope->scopeMode->value,
            'actor_id' => $grant->actorId, 'active_role_id' => $grant->activeRoleId, 'active_role_slug' => $grant->activeRoleSlug,
            'role_revision' => $grant->roleRevision, 'policy_epoch' => $grant->policyEpoch, 'access_epoch' => $grant->accessEpoch,
            'org_epoch' => max($grant->orgScopeEpoch, $grant->hierarchyEpoch), 'issued_at_unix_ms' => (int) (microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)), 'hop_count' => 0,
        ], $this->wire->headers);

        try {
            $result = $this->client->call(new WireOperation(self::REFERENCE, 'POST', self::PATH, mutation: false),
                $identity, UuidV7::generate(), null, json_encode($source, JSON_THROW_ON_ERROR), $ctx->traceparent, budget: $budget)->result;
        } catch (RuntimeException) {
            throw new WireError('source_unavailable', 503, 'Source authority unavailable.', true);
        }
        if (in_array($result->status, [403, 404, 409], true)) {
            throw TaskRuleViolation::notFound('source_unavailable', 'Message unavailable.');
        }
        $data = $result->data;
        if ($result->outcome !== WireOutcome::Applied || $result->status !== 200 || $result->replayed
            || !$budget->remainingMs() || !is_int($data->accessEpoch ?? null) || $data->accessEpoch < 1
            || ($data->principalAccessEpoch ?? null) !== $grant->accessEpoch || ($data->roleRevision ?? null) !== $grant->roleRevision
            || !is_object($data->source ?? null) || (array) $data->source != $source
            || !CreateTaskFromSourceInput::validReference((array) $data->source)) {
            throw new WireError('source_unavailable', 503, 'Source authority unavailable.', true);
        }

        $project = $data->projectId ?? null;
        if ($project !== null && ($source['space'] !== 'messenger' || !is_string($project) || !Uuid::isValid($project))) {
            throw new WireError('source_unavailable', 503, 'Invalid message project.');
        }
        $subject = $data->subject ?? null;
        if ($source['space'] === 'entity_discussions') {
            if (!is_string($subject->id ?? null) || !Uuid::isValid($subject->id)
                || !in_array($subject->type ?? null, ['task', 'deal', 'request', 'lead', 'company', 'tenant_company',
                    'contact', 'document', 'post', 'ticket', 'vertical_record'], true)) {
                throw new WireError('source_unavailable', 503, 'Invalid source authority response.');
            }
            $source['subject'] = ['type' => $subject->type, 'id' => $subject->id];
        }

        return ['source' => $source, 'projectId' => $project];
    }
}
