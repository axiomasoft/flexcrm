<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Controllers;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\DepartmentTreeService;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryWriter;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgCommand;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgHttpContext;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRead;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRequest;
use FlexCrm\Modules\Organization\Presentation\Http\Support\EtagPreconditionGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class DepartmentController
{
    public function __construct(
        private OrgHttpContext $context,
        private OrgRead $read,
        private OrgTransaction $transactions,
        private OrgDirectoryWriter $writer,
        private DepartmentTreeService $departments,
        private OrgCommand $commands,
        private EtagPreconditionGuard $etags,
        private LocalEntityCapPort $quotas,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return new JsonResponse($this->read->page($request, $this->context->actor($request, 'org.department.view'), 'departments'));
    }

    public function tree(Request $request): JsonResponse
    {
        $this->context->actor($request, 'org.department.view');

        return new JsonResponse(['data' => $this->read->tree($request, 'departments')]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->context->actor($request, 'org.department.view');
        $receipt = $this->transactions->run(fn (): array => $this->receipt($request, OrgRequest::id($id)));

        return new JsonResponse($receipt['body'], 200, ['ETag' => $receipt['etag']]);
    }

    public function store(Request $request): Response
    {
        $actor = $this->context->actor($request, 'org.department.create');
        $input = OrgRequest::input($request, ['name' => 'required|string|max:200', ...self::fields()]);

        try {
            $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
            $minimumEpoch = $proof instanceof AccessProof ? $proof->policyEpoch() : 1;
            $quota = $this->quotas->prepare($actor->accountId, 'org.department.create', 'org.departments.max', $minimumEpoch);

            return $this->commands->local($request, $actor, function () use ($request, $actor, $input, $quota): array {
                $quota->assertAndIncrement($actor->companyId, 'org.departments.max');
                $this->assertHead($actor->companyId, $input['head_user_id'] ?? null);
                $node = $this->departments->createDepartment($actor, $actor->companyId, $input['name'],
                    $input['parent_id'] ?? null, $input['code'] ?? null, $input['head_user_id'] ?? null, (int) ($input['sort_order'] ?? 0));

                return $this->receipt($request, $node->id, status: 201);
            });
        } catch (WireError $error) {
            throw OrganizationProblems::fromCode($error->errorCode, $error->httpStatus(), $error->isRetryable());
        }
    }

    public function update(Request $request, string $id): Response
    {
        $actor = $this->context->actor($request, 'org.department.edit');
        $id = OrgRequest::id($id);
        $input = OrgRequest::input($request, ['name' => 'sometimes|required|string|max:200', ...self::fields()]);
        if ($input === []) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }

        return $this->commands->local($request, $actor, function () use ($request, $actor, $id, $input): array {
            $current = $this->receipt($request, $id, lock: true);
            $this->assertCompany($actor->companyId, $current['body']['company_id']);
            $this->etags->assertMatch($request->header('If-Match'), $current['etag']);
            $this->assertHead($actor->companyId, $input['head_user_id'] ?? null);
            $changes = array_intersect_key($input, array_flip(['name', 'code', 'head_user_id', 'sort_order']));
            if (array_key_exists('parent_id', $input) && $input['parent_id'] !== $current['body']['parent_id']) {
                $this->departments->moveSubtree($actor, $actor->companyId, $id, $input['parent_id']);
            }
            if ($changes !== []) {
                $this->writer->updateDepartment($id, $actor->companyId, $changes);
            }

            return $this->receipt($request, $id);
        });
    }

    public function changeMember(Request $request, string $id): Response
    {
        $actor = $this->context->actor($request, 'org.department.edit');
        $id = OrgRequest::id($id);
        $rules = ['user_id' => ['required', OrgRequest::UUID]];
        if (!$request->isMethod('DELETE')) {
            $rules += ['member_role' => 'sometimes|required|in:member,head,deputy', 'is_primary' => 'sometimes|boolean'];
        }
        $data = OrgRequest::input($request, $rules);

        return $this->commands->local($request, $actor, function () use ($request, $actor, $id, $data): array {
            $department = $this->receipt($request, $id, lock: true);
            $this->assertCompany($actor->companyId, $department['body']['company_id']);
            if ($request->isMethod('PATCH')) {
                $this->etags->assertMatch($request->header('If-Match'), $department['etag']);
            }
            if ($request->isMethod('DELETE')) {
                $this->departments->removeMember($actor, $actor->companyId, $id, $data['user_id']);
                $this->touchDepartment($id, $actor->companyId);

                return ['status' => 204];
            }
            $current = $this->writer->lockDepartmentMember($actor->companyId, $id, $data['user_id']);
            if ($request->isMethod('PATCH') && $current === null) {
                throw OrganizationProblems::fromCode('resource_not_found', 404);
            }
            $this->assertHead($actor->companyId, $data['user_id']);
            $member = $this->departments->assignMember($actor, $actor->companyId, $id, $data['user_id'],
                $data['member_role'] ?? $current?->role ?? 'member', (bool) ($data['is_primary'] ?? $current?->is_primary ?? false));
            $this->touchDepartment($id, $actor->companyId);

            return ['status' => $request->isMethod('PATCH') ? 200 : 201, 'body' => [
                'company_id' => $actor->companyId, 'department_id' => $id, 'user_id' => $data['user_id'],
                'member_role' => $member->role, 'is_primary' => $member->isPrimary,
            ]];
        });
    }

    private function touchDepartment(string $department, string $company): void
    {
        $this->writer->updateDepartment($department, $company, []);
    }

    private function assertHead(string $company, ?string $id): void
    {
        if ($id !== null && !$this->writer->hasCompanyMember($company, $id)) {
            throw OrganizationProblems::fromCode('resource_not_found', 404);
        }
    }

    private function assertCompany(string $scope, string $company): void
    {
        if ($scope !== $company) {
            throw OrganizationProblems::fromCode('tenant_scope_mismatch', 403);
        }
    }

    private function receipt(Request $request, string $id, bool $lock = false, int $status = 200): array
    {
        $row = $this->read->one('departments', $id, $lock);
        $body = $this->read->project($request, 'departments', $row);

        return ['status' => $status, 'body' => $body, 'etag' => $this->etags->tag($row['version'], $body)];
    }

    private static function fields(): array
    {
        return [
            'parent_id' => ['sometimes', 'nullable', OrgRequest::UUID], 'code' => 'sometimes|nullable|string|max:64',
            'head_user_id' => ['sometimes', 'nullable', OrgRequest::UUID], 'sort_order' => 'sometimes|integer|between:-2147483648,2147483647',
        ];
    }
}
