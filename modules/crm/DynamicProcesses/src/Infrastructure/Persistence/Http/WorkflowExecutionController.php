<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Http;

use FlexCrm\Modules\DynamicProcesses\Application\Approval\Actions\DelegateApprovalAction;
use FlexCrm\Modules\DynamicProcesses\Application\Definition\Services\WorkflowCatalog;
use FlexCrm\Modules\DynamicProcesses\Application\Incident\Actions\RecoverWorkflowIncidentAction;
use FlexCrm\Modules\DynamicProcesses\Contracts\WorkflowRuntimePort;
use FlexCrm\Modules\DynamicProcesses\Contracts\WorkflowSignalPort;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowRecord as Record;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class WorkflowExecutionController
{
    public function __construct(private WorkflowRuntimePort $runtime, private WorkflowSignalPort $signals,
        private DelegateApprovalAction $delegate, private RecoverWorkflowIncidentAction $recovery, private WorkflowCatalog $catalog) {}

    public function start(Request $request, string $id): JsonResponse
    {
        $input = WorkflowRequest::input($request, [
            'subject_type' => ['required', 'string', 'max:96'], 'subject_id' => ['required', 'uuid'],
            'context' => ['sometimes', 'array'],
        ]);

        return WorkflowRequest::json($this->runtime->startInstance(strtolower($id), $input['subject_type'], strtolower($input['subject_id']),
            WorkflowRequest::command($request), $input['context'] ?? []), 201);
    }

    public function show(string $id): JsonResponse
    {
        return WorkflowRequest::json($this->runtime->describeInstance(strtolower($id)));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        WorkflowRequest::input($request, []);

        return WorkflowRequest::json($this->runtime->cancelInstance(strtolower($id)));
    }

    public function approvals(Request $request): JsonResponse
    {
        return WorkflowRequest::json($this->catalog->read(Record::Assignment, after: WorkflowRequest::after($request)));
    }

    public function decide(Request $request, string $id, string $decision): JsonResponse
    {
        $input = WorkflowRequest::input($request, ['assignment_id' => ['required', 'uuid']]);

        return WorkflowRequest::json($this->signals->signalApprovalDecision(strtolower($id), strtolower($input['assignment_id']),
            $decision === 'approve', WorkflowRequest::command($request)));
    }

    public function delegate(Request $request, string $id): JsonResponse
    {
        $input = WorkflowRequest::input($request, [
            'assignment_id' => ['required', 'uuid'], 'target_user_id' => ['required', 'uuid'],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        return WorkflowRequest::json($this->delegate->execute(strtolower($id), strtolower($input['assignment_id']),
            strtolower($input['target_user_id']), (int) $input['version']));
    }

    public function incidents(Request $request): JsonResponse
    {
        return WorkflowRequest::json($this->catalog->read(Record::Incident, after: WorkflowRequest::after($request)));
    }

    public function recover(Request $request, string $id, string $command): JsonResponse
    {
        WorkflowRequest::input($request, []);

        return WorkflowRequest::json($this->recovery->execute(strtolower($id), $command));
    }
}
