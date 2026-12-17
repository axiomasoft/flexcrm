<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Controllers;

use FlexCrm\Modules\Organization\Application\Actions\TransferDepartmentMemberAction;
use FlexCrm\Modules\Organization\Application\Dtos\TransferDepartmentMemberInput;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\DepartmentAdmission;
use FlexCrm\Modules\Organization\Contracts\PreparedDepartmentAdmission;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\DepartmentChangePreviewRepository;
use FlexCrm\Modules\Organization\Presentation\Http\Support\OpaqueCursorCodec;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Organization\Application\MemberRemovalService;
use FlexCrm\Modules\Organization\Application\Quotas\SeatReconciliationService;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\ControlPlaneClaims;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgCommand;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgHttpContext;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgLocalPolicy;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRead;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRequest;
use FlexCrm\Modules\Organization\Application\Actions\RemoveCompanyMemberAction;
use FlexCrm\Modules\Organization\Application\Dtos\MemberRemovalPreviewInput;
use FlexCrm\Modules\Organization\Contracts\MemberAuthority;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class MemberController
{
    public function __construct(
        private OrgHttpContext $context,
        private OrgRead $read,
        private OrgCommand $commands,
        private ControlPlaneClaims $claims,
        private MemberRemovalService $members,
        private OrgLocalPolicy $policy,
        private SeatReconciliationService $seats,
        private TransferDepartmentMemberAction $transfer,
        private OrgTransaction $transactions,
        private DepartmentChangePreviewRepository $directory,
        private OpaqueCursorCodec $cursors,
        private DepartmentAdmission $admission,
        private MemberAuthority $authority,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return OrgCommand::projectWireProblem(fn (): JsonResponse => $this->indexInScope($request));
    }

    private function indexInScope(Request $request): JsonResponse
    {
        $actor = $this->context->actor($request, 'org.member.view');
        $query = $request->query->all();
        $legacy = !array_key_exists('q', $query) && !array_key_exists('departmentId', $query);
        $department = isset($query['departmentId']) ? OrgRequest::id($query['departmentId']) : null;
        if ($department !== null) {
            $this->context->actor($request, 'org.department.view');
        }
        $search = $query['q'] ?? '';
        if (!is_string($search) || mb_strlen($search) > 200 || str_contains($search, chr(0))) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }
        $search = trim($search);
        $limit = OrgRequest::limit($request);
        $scope = OrgRead::cursorScope($request, $actor, $legacy ? 'users' :
            json_encode(['department-users', $department, $search], JSON_THROW_ON_ERROR));
        $cursor = $this->cursors->decode($query['cursor'] ?? null, $scope);

        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $access = $this->admission->prepare($proof, 'org.member.view', ['id', 'full_name', 'status', 'member_role', 'is_primary']);
        $versions = !$legacy && $proof->allows('org.member.edit') ? $this->authority->prepare($proof, 'org.member.edit') : null;
        $directory = $department === null ? null : $this->admission->prepare($proof, 'org.department.view', ['id'],
            $this->transactions->run(fn (): array => $this->directory->facts($actor->companyId, $department)));

        return new JsonResponse($this->transactions->run(function () use ($actor, $department, $search, $cursor, $limit, $scope, $access, $directory, $legacy, $versions): array {
            $access->revalidate();
            if (!$legacy && $access->project(['full_name' => 'name']) !== ['full_name' => 'name']) {
                throw OrganizationProblems::fromCode('ability_required', 403);
            }
            if ($directory !== null) {
                $directory->revalidate();
                $directory->assertRow($this->directory->facts($actor->companyId, $department));
            }
            $canPage = $access->project(['id' => $actor->companyId]) !== [];
            if ($cursor !== null && !$canPage) {
                throw OrganizationProblems::fromCode('ability_required', 403);
            }
            $rows = $this->directory->users($actor->companyId, $search, $department, $cursor, $limit, $access, $legacy);
            $sort = $legacy ? 'created_at' : 'full_name';
            $page = $canPage ? $this->cursors->page($rows, $limit, $scope, $cursor, static fn (array $row): array => [$row[$sort], $row['id']]) : [
                'data' => array_slice($rows, 0, $limit), 'meta' => ['next_cursor' => null, 'prev_cursor' => null, 'has_more' => false, 'limit' => $limit],
            ];
            $epochs = $versions === null ? [] : $this->authority->versions($actor->companyId, array_column($page['data'], 'id'));
            $page['data'] = array_map(static function (array $row) use ($epochs, $access, $versions): object {
                $values = $access->project(array_diff_key($row, ['created_at' => true]));
                if ($versions !== null && isset($values['id'])) {
                    $values += $versions(['currentVersion' => (int) ($epochs[$row['id']] ?? 1)]);
                }

                return (object) $values;
            }, $page['data']);

            return $page;
        }));
    }

    public function transferDepartmentMember(Request $request, string $id): Response
    {
        return OrgCommand::projectWireProblem(fn (): Response => $this->transferDepartmentMemberInScope($request, $id));
    }

    public function leadership(Request $request, string $id): JsonResponse
    {
        return OrgCommand::projectWireProblem(function () use ($request, $id): JsonResponse {
            $actor = $this->context->actor($request, 'org.department.view');
            $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
            if (!$proof->allows('org.member.view')) {
                throw OrganizationProblems::fromCode('ability_required', 403);
            }
            $id = OrgRequest::id($id);
            $limit = OrgRequest::limit($request);
            $scope = OrgRead::cursorScope($request, $actor, 'department-leadership:'.$id);
            $cursor = $this->cursors->decode($request->query->all()['cursor'] ?? null, $scope);
            $department = $this->admission->prepare($proof, 'org.department.view', ['head_user_id'],
                $this->transactions->run(fn (): array => $this->directory->facts($actor->companyId, $id)));
            $people = $this->admission->prepare($proof, 'org.member.view', ['id', 'full_name', 'member_role']);

            $body = $this->transactions->run(function () use ($actor, $id, $limit, $scope, $cursor, $department, $people): object {
                $department->revalidate();
                $people->revalidate();
                $row = $this->directory->department($actor->companyId, $id);
                $department->assertRow($this->directory->factsFor($row));
                $visibleHead = $department->project(['head_user_id' => $row['head_user_id']]);
                $identity = ['id' => $id, 'full_name' => 'name'];
                $visibleIdentity = $people->project($identity);
                $result = [];
                if ($visibleIdentity !== [] && array_key_exists('head_user_id', $visibleHead)) {
                    $head = $visibleHead['head_user_id'] === null ? null : $this->directory->head($actor->companyId, $visibleHead['head_user_id'], $people);
                    $result['head'] = $head === null ? null : $people->project($head);
                }
                if ($visibleIdentity === $identity && $people->project(['member_role' => 'deputy']) === ['member_role' => 'deputy']) {
                    $rows = $this->directory->users($actor->companyId, '', $id, $cursor, $limit, $people, false, deputies: true);
                    $page = $this->cursors->page($rows, $limit, $scope, $cursor, static fn (array $row): array => [$row['full_name'], $row['id']]);
                    $page['data'] = array_map(fn (array $row): array => $people->project(array_intersect_key($row, $identity)), $page['data']);
                    $result['deputies'] = $page;
                }

                return (object) $result;
            });

            return new JsonResponse($body, 200, ['Cache-Control' => 'no-store']);
        });
    }

    private function transferDepartmentMemberInScope(Request $request, string $id): Response
    {
        $actor = $this->context->actor($request, 'org.department.edit');
        $data = OrgRequest::input($request, [
            'userId' => ['required', OrgRequest::UUID], 'targetDepartmentId' => ['required', OrgRequest::UUID],
            'memberRole' => 'required|in:member,head,deputy', 'isPrimary' => 'required|boolean',
            'previewRef' => 'required|regex:/\A[a-f0-9]{64}\z/', 'expectedOrgEpoch' => 'required|integer|min:1|max:9007199254740991',
        ]);
        $input = new TransferDepartmentMemberInput(
            OrgRequest::id($id), $data['userId'], $data['targetDepartmentId'], $data['memberRole'],
            (bool) $data['isPrimary'], $data['previewRef'], (int) $data['expectedOrgEpoch'],
        );
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);

        [$sourceFacts, $targetFacts] = $this->transactions->run(fn (): array => [
            $this->directory->facts($actor->companyId, $input->departmentId, includeArchived: true),
            $this->directory->facts($actor->companyId, $input->targetDepartmentId, includeArchived: true),
        ]);
        $edit = ['user_id' => $input->userId, 'member_role' => $input->memberRole, 'is_primary' => $input->isPrimary];
        $fields = [...array_keys($edit), 'departmentId', 'orgEpoch', 'operationId'];
        $sourceInput = $edit;
        if ($sourceFacts['owner_id'] === $input->userId) {
            $sourceInput['head_user_id'] = null;
        }
        $source = $this->admission->prepare($proof, 'org.department.edit', [...$fields, 'head_user_id'], $sourceFacts, $sourceInput);
        $target = $this->admission->prepare($proof, 'org.department.edit', $fields, $targetFacts, $edit);

        return $this->commands->local($request, $actor, function (string $operation) use ($actor, $proof, $input, $source, $target): array {
            $receipt = $this->transfer->execute($actor, $proof, $input, $operation, $source, $target);

            return ['status' => 200, 'body' => self::transferReceipt($receipt, $target)];
        }, serializable: true, authorize: function () use ($actor, $input, $source, $target): void {
            $source->revalidate();
            $target->revalidate();
            $source->assertRow($this->directory->facts($actor->companyId, $input->departmentId, includeArchived: true));
            $target->assertRow($this->directory->facts($actor->companyId, $input->targetDepartmentId, includeArchived: true));
        }, projectReplay: static function (array $receipt) use ($target): array {
            $receipt['body'] = self::transferReceipt((array) $receipt['body'], $target);

            return $receipt;
        });
    }

    private static function transferReceipt(array $receipt, PreparedDepartmentAdmission $access): array
    {
        return array_intersect_key($receipt, ['orgEpoch' => true, 'operationId' => true]) +
            $access->project(array_intersect_key($receipt, ['departmentId' => true]));
    }

    public function removalPreview(Request $request, string $userId, RemoveCompanyMemberAction $remove, MemberAuthority $authority): JsonResponse
    {
        $this->context->actor($request, 'org.member.edit', spa: true);
        $data = OrgRequest::input($request, ['expectedVersion' => 'required|integer|min:1|max:9007199254740991']);
        $input = new MemberRemovalPreviewInput(OrgRequest::id($userId), (int) $data['expectedVersion']);
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $project = $authority->prepare($proof, 'org.member.edit', ['user_id' => $input->userId]);
        $decision = ['claims' => $this->claims->capture($request),
            'sessionEpoch' => $proof->sessionEpoch(), 'sessionKey' => $proof->sessionKey()];
        $body = $this->transactions->run(fn () => $project($remove->preview($input, $decision)));

        return new JsonResponse((object) $body, headers: ['Cache-Control' => 'no-store']);
    }

    public function destroy(Request $request, string $userId): Response
    {
        $actor = $this->context->actor($request, 'wsp.member.remove');
        OrgRequest::input($request, []);
        $identity = OrgRequest::id($userId);
        $claims = $this->claims->capture($request);

        return $this->commands->local($request, $actor, function (string $operation) use ($actor, $identity, $claims): array {
            $this->members->remove($actor, $identity, $claims, $operation);

            return ['status' => 204];
        });
    }

    public function reconcile(Request $request): Response
    {
        $actor = $this->context->actor($request, 'wsp.member.remove');
        $input = OrgRequest::input($request, [
            'freeze_user_id' => ['required_with:activate_user_id', OrgRequest::UUID],
            'activate_user_id' => ['required_with:freeze_user_id', OrgRequest::UUID, 'different:freeze_user_id'],
        ]);

        try {
            return $this->commands->local($request, $actor, function () use ($actor, $input): array {
                if ($input === []) {
                    $result = $this->members->reconcile($actor, $this->policy->limit($actor->accountId, 'org.seats.max'));
                } else {
                    $changed = $this->seats->exchange($actor->accountId, $input['freeze_user_id'], $input['activate_user_id']);
                    $result = ['frozen' => $changed, 'unfrozen' => $changed];
                }

                return ['status' => 200, 'body' => $result];
            });
        } catch (WireError $error) {
            throw OrganizationProblems::fromCode($error->errorCode, $error->status, $error->retryable);
        }
    }
}
