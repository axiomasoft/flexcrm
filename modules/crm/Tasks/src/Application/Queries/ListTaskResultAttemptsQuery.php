<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use FlexCrm\Modules\Access\Contracts\{FieldPolicyEnforcer, FieldPolicyMode, PreparedAuthorization};
use FlexCrm\Modules\Tasks\Application\Dtos\{GetTaskInput, TasksPayloadOutput};
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\Task\{TaskRuleViolation, TaskSnapshot};
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\RecordTaskResultRepository;
use FlexCrm\Sdk\Attributes\{ExposeRest, FromRoute, HttpMethod, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Contracts\Encryption\{DecryptException, Encrypter};
use Illuminate\Http\Request;
use Ramsey\Uuid\Uuid;

#[Operation(id: 'tasks.task.result_attempts', mutation: false, summary: 'List task result attempts')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/{id}/result-attempts')]
#[RequiresPermission('tsk.task.view')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class ListTaskResultAttemptsQuery
{
    private const array FIELDS = [
        'attemptNo', 'reviewState', 'version', 'submittedAt', 'decidedAt', 'result', 'result.text', 'result.url', 'result.files', 'result.files.nodeId', 'result.files.revisionId', 'result.files.revisionKind', 'reason',
    ];

    public function __construct(
        private TaskAccess $tasks,
        private RecordTaskResultRepository $results,
        private FieldPolicyEnforcer $projection,
        private Encrypter $cursors,
        private Request $request,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] GetTaskInput $input, OperationContext $ctx): TasksPayloadOutput
    {
        $params = $this->request->query->all();
        $cursor = $params['cursor'] ?? null;
        $limit = $params['limit'] ?? '25';
        if (!Uuid::isValid($input->id) || strlen($input->id) !== 36 || $this->request->route('id') !== $input->id
            || array_diff(array_keys($params), ['cursor', 'limit'])
            || !is_string($limit) || !preg_match('/\A(?:[1-9][0-9]?|100)\z/', $limit)
            || ($cursor !== null && (!is_string($cursor) || strlen($cursor) > 2048))) {
            throw TaskRuleViolation::invalidInput('Invalid task history request.', 'validation_failed');
        }

        $snapshot = $this->tasks->snapshot(strtolower($input->id));
        $grant = $this->tasks->authorize($snapshot, 'tsk.task.view', input: null, fields: self::FIELDS);
        foreach (['attemptNo', 'reviewState', 'version'] as $required) {
            if (!$grant->fields->mode($required)->covers(FieldPolicyMode::ReadOnly)) {
                throw TaskRuleViolation::denied('authorization_denied', 'Result history is unavailable.');
            }
        }

        return $this->tasks->withLockedTask($snapshot, $grant, function (TaskSnapshot $task) use ($grant, $ctx, $cursor, $limit): TasksPayloadOutput {
            $this->results->assertScope($grant, $ctx);

            return $this->page($task, $grant, $cursor, (int) $limit);
        });
    }

    private function page(TaskSnapshot $task, PreparedAuthorization $grant, ?string $cursor, int $limit): TasksPayloadOutput
    {
        $scope = hash('sha256', implode('/', [
            'tasks.task.result_attempts', $grant->accountId, $task->companyId, $task->id, $task->version,
            $grant->actorId, $grant->sessionId, $grant->sessionEpoch, $grant->activeRoleId, $grant->roleRevision,
            $grant->policyEpoch, $grant->accessEpoch, $grant->orgScopeEpoch, $grant->hierarchyEpoch, $limit,
        ])).'/';
        $before = null;
        if ($cursor !== null) {
            try {
                $token = $this->cursors->decrypt($cursor, false);
            } catch (DecryptException) {
                throw TaskRuleViolation::invalidInput('Invalid task cursor.', 'invalid_cursor');
            }
            if (!is_string($token) || !str_starts_with($token, $scope) || !ctype_digit(substr($token, strlen($scope)))) {
                throw TaskRuleViolation::invalidInput('Invalid task cursor.', 'invalid_cursor');
            }
            $before = (int) substr($token, strlen($scope));
        }

        $rows = $this->results->history($task, $before, $limit);
        $items = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $items[] = $this->projection->projectRead($grant->fields, [
                'attemptNo' => (int) $row->attempt_no, 'reviewState' => $row->decision, 'version' => (int) $row->version,
                'submittedAt' => $row->submitted_at, 'decidedAt' => $row->decided_at, 'reason' => $row->reason,
                'result' => $row->result_text !== null ? ['text' => $row->result_text]
                    : ($row->result_url !== null ? ['url' => $row->result_url] : ['files' => $row->files]),
            ]);
        }
        $next = count($rows) > $limit ? $this->cursors->encrypt($scope.$rows[$limit - 1]->attempt_no, false) : null;

        return new TasksPayloadOutput(['items' => $items, 'nextCursor' => $next]);
    }
}
