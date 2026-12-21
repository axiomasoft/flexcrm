<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Wire;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskFromSourceInput;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final readonly class ReadSceneSourceClient
{
    public const string OPERATION = 'files.scenes.read_source';
    public const string PATH = '/internal/v1/collab/scenes/read-source';

    public function __construct(
        private WireClient $client,
        private WireProtocol $wire,
    ) {}

    /**
     * Confirm canvas shape existence and actor read access with the Files cell before local Tasks commit.
     *
     * @param array{kind:string,nodeId:string,objectId:string,revisionId?:string} $source
     * @return array{source: array{kind:string,nodeId:string,objectId:string,revisionId?:string}, revisionId: string, projectId: ?string}
     */
    public function confirm(
        ScopeContext $scope,
        PreparedAuthorization $grant,
        OperationContext $ctx,
        array $source,
        WireDeadlineBudget $budget,
    ): array {
        $identity = WireContext::fromClaims([
            'issuer_cell' => 'crm',
            'audience_cell' => 'files',
            'account_id' => $scope->accountId,
            'incarnation' => $scope->incarnation,
            'company_id' => $scope->scopeId,
            'company_mode' => $scope->scopeMode->value,
            'actor_id' => $grant->actorId,
            'active_role_id' => $grant->activeRoleId,
            'active_role_slug' => $grant->activeRoleSlug,
            'role_revision' => $grant->roleRevision,
            'policy_epoch' => $grant->policyEpoch,
            'access_epoch' => $grant->accessEpoch,
            'org_epoch' => max($grant->orgScopeEpoch, $grant->hierarchyEpoch),
            'issued_at_unix_ms' => (int) (microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => 0,
        ], $this->wire->headers);

        try {
            $result = $this->client->call(
                new WireOperation(self::OPERATION, 'POST', self::PATH, mutation: false),
                $identity,
                UuidV7::generate(),
                null,
                json_encode($source, JSON_THROW_ON_ERROR),
                $ctx->traceparent,
                budget: $budget,
            )->result;
        } catch (RuntimeException) {
            throw new WireError('source_unavailable', 503, 'Canvas source authority unavailable.', true);
        }

        if (in_array($result->status, [403, 404, 409], true)) {
            throw TaskRuleViolation::notFound('source_unavailable', 'Canvas shape unavailable.');
        }

        $data = $result->data;
        if (
            $result->outcome !== WireOutcome::Applied
            || $result->status !== 200
            || $result->replayed
            || !$budget->remainingMs()
            || !is_int($data->accessEpoch ?? null)
            || $data->accessEpoch < 1
            || ($data->principalAccessEpoch ?? null) !== $grant->accessEpoch
            || ($data->roleRevision ?? null) !== $grant->roleRevision
            || !is_string($data->revisionId ?? null)
            || !Uuid::isValid($data->revisionId)
            || !is_object($data->source ?? null)
            || (array) $data->source != $source
            || !CreateTaskFromSourceInput::validReference((array) $data->source)
        ) {
            throw new WireError('source_unavailable', 503, 'Canvas source authority unavailable.', true);
        }

        $projectId = $data->projectId ?? null;
        if ($projectId !== null && (!is_string($projectId) || !Uuid::isValid($projectId))) {
            throw new WireError('source_unavailable', 503, 'Invalid canvas project.');
        }

        return [
            'source' => $source,
            'revisionId' => $data->revisionId,
            'projectId' => $projectId,
        ];
    }
}
