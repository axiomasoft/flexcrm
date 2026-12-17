<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Controllers;

use FlexCrm\Modules\Organization\Application\Actions\DepartmentChangePreviewAction;
use FlexCrm\Modules\Organization\Application\Actions\TransferDepartmentMemberAction;
use FlexCrm\Modules\Organization\Application\DepartmentTreeService;
use FlexCrm\Modules\Organization\Application\Dtos\DepartmentChangePreviewInput;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Application\Ports\SerializableOrgTransaction;

use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryWriter;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\DepartmentAdmission;
use FlexCrm\Modules\Organization\Contracts\PreparedDepartmentAdmission;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgCommand;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgHttpContext;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRead;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgLocalPolicy;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRequest;
use FlexCrm\Modules\Organization\Presentation\Http\Resources\OrgResource;
use FlexCrm\Modules\Organization\Presentation\Http\Support\EtagPreconditionGuard;
use FlexCrm\Modules\Organization\Presentation\Http\Support\OpaqueCursorCodec;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\DepartmentChangePreviewRepository;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\PgDepartmentRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class DepartmentController
{
    private const array FIELDS = [...OrgResource::DEPARTMENT, 'version', 'hasChildren', 'status', 'orgEpoch', 'operationId'];
    private const array MEMBER_FIELDS = ['department_id', 'company_id', 'user_id', 'member_role', 'is_primary'];
    private const array IMPACT_FIELDS = [
        'impact', 'impact.departmentCount', 'impact.memberCount', 'impact.affectedProjectCount',
        'impact.affectedProjectIds', 'impact.unassignedTaskCount', 'impact.lostPermissions',
    ];

    public function __construct(
        private OrgHttpContext $context,
        private OrgRead $read,
        private OrgTransaction $transactions,
        private OrgDirectoryWriter $writer,
        private DepartmentTreeService $departments,
        private OrgCommand $commands,
        private EtagPreconditionGuard $etags,
        private LocalEntityCapPort $quotas,
        private OpaqueCursorCodec $cursors,
        private PgDepartmentRepository $nodes,
        private DepartmentChangePreviewRepository $previewRows,
        private DepartmentChangePreviewAction $preview,
        private TransferDepartmentMemberAction $transfers,
        private OrgLocalPolicy $policy,
        private DepartmentAdmission $admission,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return OrgCommand::projectWireProblem(fn (): JsonResponse => $this->indexInScope($request));
    }

    private function indexInScope(Request $request): JsonResponse
    {
        $actor = $this->context->actor($request, 'org.department.view');
        $query = $request->query->all();
        $filterParent = array_key_exists('parentId', $query);
        $legacy = !$filterParent && !array_key_exists('q', $query);
        $parent = isset($query['parentId']) && $query['parentId'] !== '' ? OrgRequest::id($query['parentId']) : null;
        $search = $query['q'] ?? '';
        if (!is_string($search) || mb_strlen($search) > 200 || str_contains($search, chr(0))) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }
        $search = trim($search);
        $limit = OrgRequest::limit($request);
        $scope = OrgRead::cursorScope($request, $actor, $legacy ? 'departments' :
            json_encode(['department-nodes', $filterParent, $parent, $search], JSON_THROW_ON_ERROR));
        $cursor = $this->cursors->decode($query['cursor'] ?? null, $scope);
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $access = $this->admission->prepare($proof, 'org.department.view', self::FIELDS);

        return new JsonResponse($this->transactions->run(function () use ($request, $actor, $filterParent, $parent, $search, $cursor, $limit, $scope, $proof, $access, $legacy): array {
            $access->revalidate();
            if (!$legacy && $access->project(['name' => 'name']) !== ['name' => 'name']) {
                throw OrganizationProblems::fromCode('ability_required', 403);
            }
            if ($parent !== null) {
                $access->assertRow($this->previewRows->facts($actor->companyId, $parent));
            }
            $canPage = $access->project(['id' => $actor->companyId]) !== [];
            if ($cursor !== null && !$canPage) {
                throw OrganizationProblems::fromCode('ability_required', 403);
            }
            $rows = $this->nodes->listNodes($actor->companyId, $filterParent, $parent, $search, $cursor, $limit, $access, $legacy);
            $sort = $legacy ? 'created_at' : 'name';
            $page = $canPage ? $this->cursors->page($rows, $limit, $scope, $cursor, static fn (array $row): array => [$row[$sort], $row['id']]) : [
                'data' => array_slice($rows, 0, $limit), 'meta' => ['next_cursor' => null, 'prev_cursor' => null, 'has_more' => false, 'limit' => $limit],
            ];
            if (!$legacy) {
                $page['permissions'] = array_values(array_filter(
                    ['org.department.create', 'org.department.edit', 'org.department.delete'], $proof->allows(...),
                ));
            }
            $visibleRows = $this->nodes->sanitizeAncestry($actor->companyId, $page['data'], $access);
            $page['data'] = array_map(function (array $row) use ($request, $access, $legacy): object {
                $body = $this->read->project($request, 'departments', $row);
                if (!$legacy) {
                    $body += ['hasChildren' => (bool) $row['hasChildren'], 'version' => (int) $row['version']];
                }

                return (object) $access->project($body);
            }, $visibleRows);

            return $page;
        }));
    }

    public function tree(Request $request): JsonResponse
    {
        return OrgCommand::projectWireProblem(fn (): JsonResponse => $this->treeInScope($request));
    }

    private function treeInScope(Request $request): JsonResponse
    {
        $actor = $this->context->actor($request, 'org.department.view');
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $access = $this->admission->prepare($proof, 'org.department.view', self::FIELDS);
        $nodes = $this->transactions->run(function () use ($request, $actor, $access): array {
            $access->revalidate();

            $rows = $this->nodes->sanitizeAncestry($actor->companyId, $this->nodes->visibleTree($actor->companyId, $access), $access);

            return array_map(fn (array $row): object => (object) $access->project($this->read->project($request, 'departments', $row)), $rows);
        });

        return new JsonResponse(['data' => $nodes]);
    }

    public function changePreview(Request $request): JsonResponse
    {
        return OrgCommand::projectWireProblem(fn (): JsonResponse => $this->changePreviewInScope($request));
    }

    private function changePreviewInScope(Request $request): JsonResponse
    {
        $actor = $this->context->actor($request, 'org.department.edit');
        $input = OrgRequest::input($request, [
            'departmentId' => ['required', OrgRequest::UUID], 'change' => 'required|in:move,close,reassign',
            'expectedVersion' => 'required|integer|min:1|max:9007199254740991',
            'parentId' => ['sometimes', 'nullable', 'prohibited_if:change,reassign', OrgRequest::UUID],
            'headId' => ['sometimes', 'nullable', 'prohibited_if:change,reassign', OrgRequest::UUID],
            'userId' => ['required_if:change,reassign', 'prohibited_unless:change,reassign', OrgRequest::UUID],
            'targetDepartmentId' => ['required_if:change,reassign', 'prohibited_unless:change,reassign', OrgRequest::UUID],
            'memberRole' => 'sometimes|prohibited_unless:change,reassign|in:member,head,deputy',
            'isPrimary' => 'sometimes|prohibited_unless:change,reassign|boolean',
        ]);
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        if (!$this->transactions instanceof SerializableOrgTransaction) {
            throw OrganizationProblems::fromCode('tenant_authority_unavailable', 503);
        }
        $change = DepartmentChangePreviewInput::from($input);
        $permission = $change->change === 'close' ? 'org.department.delete' : 'org.department.edit';
        $fields = match ($change->change) {
            'reassign' => ['user_id' => $change->userId, 'member_role' => $change->memberRole, 'is_primary' => $change->isPrimary],
            'close' => ['status' => 'closed'],
            default => $change->parentSpecified ? ['parent_id' => $change->parentId] : [],
        };
        if ($change->headSpecified) {
            $fields['head_user_id'] = $change->headId;
        }
        [$source, $target, $descendants, , $closeMovesMembers] = $this->prepareChange($actor, $proof, $change, $permission, $fields);
        $result = $this->transactions->runSerializable(function () use ($actor, $proof, $change, $source, $target, $descendants, $closeMovesMembers): array {
            $this->context->assertActive($actor, fence: true);
            $this->policy->assertEpochs($actor, $proof);

            return $this->preview->execute($actor, $proof, $change, $source, $target, $descendants, $closeMovesMembers);
        });

        return new JsonResponse($result, headers: ['Cache-Control' => 'no-store']);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return OrgCommand::projectWireProblem(fn (): JsonResponse => $this->showInScope($request, $id));
    }

    private function showInScope(Request $request, string $id): JsonResponse
    {
        $actor = $this->context->actor($request, 'org.department.view');
        $id = OrgRequest::id($id);
        $access = $this->prepare($request, $actor, 'org.department.view', $id);
        $ancestry = $this->collectionAccess($request);
        $receipt = $this->transactions->run(function () use ($request, $actor, $id, $access, $ancestry): array {
            $access->revalidate();
            $ancestry?->revalidate();
            $access->assertRow($this->previewRows->facts($actor->companyId, $id));

            return $this->receipt($request, $id, $actor->companyId, $access, $ancestry);
        });

        return $this->withWriteEtag(new JsonResponse((object) $receipt['body'], 200, [
            'ETag' => $receipt['etag'], 'Cache-Control' => 'no-store',
        ]), 200);
    }

    public function store(Request $request): Response
    {
        return OrgCommand::projectWireProblem(fn (): Response => $this->storeInScope($request));
    }

    private function storeInScope(Request $request): Response
    {
        $actor = $this->context->actor($request, 'org.department.create');
        $input = OrgRequest::input($request, ['name' => 'required|string|max:200', ...self::fields()]);
        $parent = $input['parent_id'] ?? null;
        $access = $this->prepare($request, $actor, 'org.department.create', $parent, $input);
        $ancestry = $this->collectionAccess($request);

        try {
            $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
            $minimumEpoch = $proof instanceof AccessProof ? $proof->policyEpoch() : 1;
            $quota = $this->quotas->prepare($actor->accountId, 'org.department.create', 'org.departments.max', $minimumEpoch);

            $response = $this->commands->local($request, $actor, function () use ($request, $actor, $input, $quota, $access, $ancestry): array {
                $quota->assertAndIncrement($actor->companyId, 'org.departments.max');
                $this->assertActivePerson($actor->companyId, $input['head_user_id'] ?? null);
                $node = $this->departments->createDepartment($actor, $actor->companyId, $input['name'],
                    $input['parent_id'] ?? null, $input['code'] ?? null, $input['head_user_id'] ?? null, (int) ($input['sort_order'] ?? 0));

                return $this->receipt($request, $node->id, $actor->companyId, $access, $ancestry, status: 201);
            }, authorize: function () use ($access, $actor, $parent, $ancestry): void {
                $this->departments->lockCompany($actor->companyId);
                $access->revalidate();
                $ancestry?->revalidate();
                $facts = $parent === null ? ['company_id' => $actor->companyId] :
                    $this->previewRows->factsFor($this->previewRows->department($actor->companyId, $parent, locked: true));
                $access->assertRow($facts);
            }, projectReplay: fn (array $receipt): array => $this->projectReplay($receipt, $access, $actor->companyId, $ancestry));

            return $this->withWriteEtag($response, 201);
        } catch (WireError $error) {
            throw OrganizationProblems::fromCode($error->errorCode, $error->status, $error->retryable);
        }
    }

    public function update(Request $request, string $id): Response
    {
        return OrgCommand::projectWireProblem(fn (): Response => $this->updateInScope($request, $id));
    }

    private function updateInScope(Request $request, string $id): Response
    {
        $id = OrgRequest::id($id);
        $input = OrgRequest::input($request, [
            'name' => 'sometimes|required|string|max:200', ...self::fields(),
            'status' => 'sometimes|required|in:closed',
            'previewRef' => 'sometimes|required|regex:/\A[a-f0-9]{64}\z/',
            'expectedOrgEpoch' => 'sometimes|required|integer|min:1|max:9007199254740991',
        ]);
        if ($input === []) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }
        $hasPreview = isset($input['previewRef']) || isset($input['expectedOrgEpoch']);
        if ($hasPreview && !isset($input['previewRef'], $input['expectedOrgEpoch'])) {
            throw OrganizationProblems::fromCode('department_preview_required', 409);
        }
        $closing = ($input['status'] ?? null) === 'closed';
        $capability = $closing ? 'org.department.delete' : 'org.department.edit';
        $actor = $this->context->actor($request, $capability);
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);

        $change = new DepartmentChangePreviewInput(
            departmentId: $id, change: $closing ? 'close' : 'move', expectedVersion: null,
            parentId: $input['parent_id'] ?? null, parentSpecified: array_key_exists('parent_id', $input),
            headId: $input['head_user_id'] ?? null, headSpecified: array_key_exists('head_user_id', $input),
        );
        [$source, $target, $descendants, $targetId, $closeMovesMembers] = $this->prepareChange($actor, $proof, $change, $capability,
            array_diff_key($input, array_flip(['previewRef', 'expectedOrgEpoch'])), true, $hasPreview);
        $view = $this->prepare($request, $actor, 'org.department.view', $id, archived: $closing);
        $ancestry = $this->collectionAccess($request);
        try {
            $quota = $closing ? $this->quotas->prepare($actor->accountId, $capability, 'org.departments.max', $proof->policyEpoch()) : null;

            $response = $this->commands->local($request, $actor, function (string $operation) use ($request, $actor, $proof, $id, $input, $closing, $quota, $change, $source, $target, $view, $descendants, $hasPreview, $closeMovesMembers, $ancestry): array {
                $this->departments->lockCompany($actor->companyId);
                $row = $this->previewRows->department($actor->companyId, $id, locked: true);
                $source->assertRow($this->previewRows->factsFor($row));
                $current = $this->receipt($request, $id, $actor->companyId, $view, $ancestry);
                $this->etags->assertMatch($request->header('If-Match'), $current['etag']);
                $moving = array_key_exists('parent_id', $input) && $input['parent_id'] !== $row['parent_id'];
                if ($closing || $moving || $hasPreview) {
                    if (!$hasPreview) {
                        throw OrganizationProblems::fromCode('department_preview_required', 409);
                    }
                    $plan = $this->preview->confirm($actor, $proof, $change, $input['previewRef'],
                        (int) $input['expectedOrgEpoch'], $source, $target, $descendants, $closeMovesMembers);
                    if ($closing) {
                        $targetId = $plan['target']['id'] ?? null;
                        foreach ($plan['children'] as $child) {
                            $this->departments->moveSubtree($actor, $actor->companyId, $child['id'], $targetId);
                        }
                        $existing = array_column(array_filter($plan['members'], static fn (array $member): bool => $member['department_id'] === $targetId), null, 'user_id');
                        foreach ($plan['sourceMembers'] as $member) {
                            $destination = $existing[$member['user_id']] ?? $member;
                            $this->transfers->moveMember($actor, $member, $targetId, $destination['role'], $member['is_primary'] || $destination['is_primary']);
                        }
                        if ($plan['sourceMembers'] !== []) {
                            $this->touchDepartment($targetId, $actor->companyId);
                        }
                        $this->touchDepartment($id, $actor->companyId);
                        $closed = $this->receipt($request, $id, $actor->companyId, $view, $ancestry);
                        $epoch = $this->departments->archiveDepartment($actor, $actor->companyId, $id, $quota);
                        $closed['body'] += $view->project(['status' => 'closed']) + ['orgEpoch' => $epoch, 'operationId' => $operation];

                        return $closed;
                    }
                    if ($moving) {
                        $this->departments->moveSubtree($actor, $actor->companyId, $id, $input['parent_id']);
                    }
                } else {
                    $this->assertActivePerson($actor->companyId, $input['head_user_id'] ?? null);
                }
                $changes = array_intersect_key($input, array_flip(['name', 'code', 'head_user_id', 'sort_order']));
                if ($changes !== []) {
                    $this->writer->updateDepartment($id, $actor->companyId, $changes);
                }

                return $this->receipt($request, $id, $actor->companyId, $view, $ancestry);
            }, serializable: $closing || $hasPreview || array_key_exists('parent_id', $input),
                authorize: function () use ($actor, $id, $closing, $source, $target, $targetId, $view, $ancestry): void {
                    $this->revalidate($source, $actor, $id, $closing);
                    $this->revalidate($view, $actor, $id, $closing);
                    $ancestry?->revalidate();
                    if ($target !== null) {
                        $this->revalidate($target, $actor, $targetId, true);
                    }
                },
                projectReplay: fn (array $receipt): array => $this->projectReplay($receipt, $view, $actor->companyId, $ancestry));

            return $this->withWriteEtag($response, 200);
        } catch (WireError $error) {
            throw OrganizationProblems::fromCode($error->errorCode, $error->status, $error->retryable);
        }
    }

    public function changeMember(Request $request, string $id): Response
    {
        return OrgCommand::projectWireProblem(fn (): Response => $this->changeMemberInScope($request, $id));
    }

    private function changeMemberInScope(Request $request, string $id): Response
    {
        $actor = $this->context->actor($request, 'org.department.edit');
        $id = OrgRequest::id($id);
        $rules = ['user_id' => ['required', OrgRequest::UUID]];
        if (!$request->isMethod('DELETE')) {
            $rules += ['member_role' => 'sometimes|required|in:member,head,deputy', 'is_primary' => 'sometimes|boolean'];
        }
        if ($request->isMethod('POST')) {
            $rules['add_only'] = 'sometimes|boolean:strict';
        }
        $data = OrgRequest::input($request, $rules);
        $addOnly = $data['add_only'] ?? false;
        unset($data['add_only']);
        if ($addOnly && ($data['is_primary'] ?? null) !== false) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }

        $access = $this->prepare($request, $actor, 'org.department.edit', $id, $data, fields: self::MEMBER_FIELDS);
        $view = $request->isMethod('PATCH') ? $this->prepare($request, $actor, 'org.department.view', $id) : null;
        $ancestry = $view === null ? null : $this->collectionAccess($request);

        return $this->commands->local($request, $actor, function () use ($request, $actor, $id, $data, $access, $view, $addOnly, $ancestry): array {
            $this->departments->lockCompany($actor->companyId);
            $row = $this->previewRows->department($actor->companyId, $id, locked: true);
            $access->assertRow($this->previewRows->factsFor($row));
            if ($view !== null) {
                $this->etags->assertMatch($request->header('If-Match'), $this->receipt($request, $id, $actor->companyId, $view, $ancestry)['etag']);
            }
            if ($request->isMethod('DELETE')) {
                $this->departments->removeMember($actor, $actor->companyId, $id, $data['user_id']);
                $this->touchDepartment($id, $actor->companyId);

                return ['status' => 204];
            }
            $this->assertActivePerson($actor->companyId, $data['user_id']);
            $current = $this->previewRows->memberships($actor->companyId, [$id], $data['user_id'], locked: true)[0] ?? null;
            if ($addOnly && $current !== null) {
                throw OrganizationProblems::fromCode('department_member_already_assigned', 409);
            }
            if ($request->isMethod('PATCH') && $current === null) {
                throw OrganizationProblems::fromCode('resource_not_found', 404);
            }
            $member = $this->departments->assignMember($actor, $actor->companyId, $id, $data['user_id'],
                $data['member_role'] ?? $current['role'] ?? 'member', (bool) ($data['is_primary'] ?? $current['is_primary'] ?? false), $addOnly);
            $this->touchDepartment($id, $actor->companyId);

            return ['status' => $request->isMethod('PATCH') ? 200 : 201, 'body' => $access->project([
                'company_id' => $actor->companyId, 'department_id' => $id, 'user_id' => $data['user_id'],
                'member_role' => $member->role, 'is_primary' => $member->isPrimary,
            ])];
        }, authorize: function () use ($access, $view, $actor, $id, $ancestry): void {
            $this->revalidate($access, $actor, $id);
            if ($view !== null) {
                $this->revalidate($view, $actor, $id);
                $ancestry?->revalidate();
            }
        }, projectReplay: fn (array $receipt): array => $this->projectReplay($receipt, $access));
    }

    private function touchDepartment(string $department, string $company): void
    {
        $this->writer->updateDepartment($department, $company, []);
    }

    private function assertActivePerson(string $company, ?string $id): void
    {
        if ($id !== null && !array_key_exists($id, $this->previewRows->activeUsers($company, [$id], locked: true))) {
            throw OrganizationProblems::fromCode('resource_not_found', 404);
        }
    }

    private function prepare(
        Request $request, OrgActorContext $actor, string $permission, ?string $id,
        ?array $input = null, bool $archived = false, array $fields = self::FIELDS,
    ): PreparedDepartmentAdmission {
        $facts = $this->transactions->run(fn (): array => $id === null
            ? ['company_id' => $actor->companyId]
            : $this->previewRows->facts($actor->companyId, $id, $archived));

        return $this->admission->prepare($request->attributes->get(AccessProof::REQUEST_ATTRIBUTE), $permission,
            array_values(array_unique([...$fields, ...array_keys($input ?? [])])), $facts, $input);
    }

    /** @return array{PreparedDepartmentAdmission, ?PreparedDepartmentAdmission, array<string, PreparedDepartmentAdmission>, ?string, bool} */
    private function prepareChange(
        OrgActorContext $actor, AccessProof $proof, DepartmentChangePreviewInput $change, string $permission,
        array $input, bool $archived = false, bool $hasPreview = false,
    ): array {
        [$source, $target, $descendants, $targetId, $closeMovesMembers] = $this->transactions->run(function () use ($actor, $change, $archived, $hasPreview): array {
            $row = $this->previewRows->department($actor->companyId, $change->departmentId, includeArchived: $archived);
            $id = match ($change->change) {
                'reassign' => $change->targetDepartmentId,
                'close' => $change->parentSpecified ? $change->parentId : $row['parent_id'],
                default => $change->parentSpecified ? $change->parentId : ($hasPreview || !$archived ? $row['parent_id'] : null),
            };

            $children = [];
            if ($change->change === 'close' || ($change->change === 'move' && ($change->parentSpecified || !$archived || $hasPreview))) {
                foreach ($this->previewRows->subtree($actor->companyId, $row['path'], false) as $child) {
                    if ($child['id'] !== $row['id']) {
                        $children[$child['id']] = $this->previewRows->factsFor($child);
                    }
                }
            }

            return [$this->previewRows->factsFor($row),
                $id === null ? null : $this->previewRows->facts($actor->companyId, $id, $archived), $children, $id,
                $change->change === 'close' && $this->previewRows->hasMembers($actor->companyId, $row['id'])];
        });

        $edit = $change->change === 'reassign' ? $input : ['parent_id' => $change->parentId];
        $prepared = [];
        foreach ($descendants as $id => $facts) {
            $prepared[$id] = $this->admission->prepare($proof, 'org.department.edit', array_keys($edit), $facts, $edit);
        }

        if ($change->change === 'reassign' && $source['owner_id'] === $change->userId) {
            $input['head_user_id'] = null;
        }
        $destinationEdit = $closeMovesMembers ? $edit + ['user_id' => null, 'member_role' => null, 'is_primary' => null] : $edit;

        return [
            $this->admission->prepare($proof, $permission, [...array_keys($input), ...self::IMPACT_FIELDS], $source, $input),
            $target === null ? null : $this->admission->prepare($proof, 'org.department.edit', array_keys($destinationEdit), $target, $destinationEdit),
            $prepared,
            $targetId,
            $closeMovesMembers,
        ];
    }

    private function revalidate(PreparedDepartmentAdmission $access, OrgActorContext $actor, ?string $id, bool $archived = false): void
    {
        $access->revalidate();
        $facts = $id === null ? ['company_id' => $actor->companyId] : $this->previewRows->facts($actor->companyId, $id, $archived);
        $access->assertRow($facts);
    }

    /** Preserve the strong write precondition when an ingress compresses the representation. */
    private function withWriteEtag(Response $response, int $status): Response
    {
        $etag = $response->headers->get('ETag');
        if ($response->getStatusCode() === $status && $etag !== null) {
            $response->headers->set('FlexCrm-Write-ETag', $etag);
        }

        return $response;
    }

    private function collectionAccess(Request $request): ?PreparedDepartmentAdmission
    {
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);

        return $proof->allows('org.department.view') ?
            $this->admission->prepare($proof, 'org.department.view', ['id']) : null;
    }

    private function projectReplay(array $receipt, PreparedDepartmentAdmission $access, ?string $company = null, ?PreparedDepartmentAdmission $ancestry = null): array
    {
        if (isset($receipt['body'])) {
            $original = (array) $receipt['body'];
            $row = $company === null ? $original : $this->nodes->sanitizeAncestry($company, [$original], $ancestry)[0];
            $receipt['body'] = $access->project($row) + array_intersect_key($original, ['orgEpoch' => true, 'operationId' => true]);
            $version = $receipt['version'] ?? $original['version'] ?? null;
            if (isset($receipt['etag'], $version) && $receipt['body'] !== $original) {
                $receipt['etag'] = $this->etags->tag((int) $version, array_intersect_key($receipt['body'], array_flip(OrgResource::DEPARTMENT)));
            }
        }

        return $receipt;
    }

    private function receipt(Request $request, string $id, string $company, PreparedDepartmentAdmission $access, ?PreparedDepartmentAdmission $ancestry, int $status = 200): array
    {
        $row = $this->read->one('departments', $id);
        $row = $this->nodes->sanitizeAncestry($company, [$row], $ancestry)[0];
        $visible = $access->project($this->read->project($request, 'departments', $row) + ['version' => $row['version']]);
        $body = array_intersect_key($visible, array_flip(OrgResource::DEPARTMENT));

        return ['status' => $status, 'body' => $visible, 'etag' => $this->etags->tag($row['version'], $body), 'version' => $row['version']];
    }

    private static function fields(): array
    {
        return [
            'parent_id' => ['sometimes', 'nullable', OrgRequest::UUID], 'code' => 'sometimes|nullable|string|max:64',
            'head_user_id' => ['sometimes', 'nullable', OrgRequest::UUID], 'sort_order' => 'sometimes|integer|between:-2147483648,2147483647',
        ];
    }
}
