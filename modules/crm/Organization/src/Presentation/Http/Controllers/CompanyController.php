<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Controllers;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use DateTimeImmutable;
use FlexChassis\Kernel\Entitlements\RequiresEntitlement;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutbox;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use FlexCrm\Modules\Organization\Application\Quotas\ThreePhaseSeatCustodyService;
use FlexCrm\Modules\Organization\Contracts\CompanyTreeService;
use FlexCrm\Modules\Organization\Domain\OrgDomainEvent;
use FlexCrm\Modules\Organization\Domain\RussianCompanyRequisites;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryWriter;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\ControlPlaneClaims;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgCommand;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgHttpContext;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgLocalPolicy;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRead;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRequest;
use FlexCrm\Modules\Organization\Presentation\Http\Support\EtagPreconditionGuard;
use FlexCrm\Modules\Organization\Application\Actions\RemoveCompanyMemberAction;
use FlexCrm\Modules\Organization\Application\Dtos\MemberRemovalPreviewInput;
use FlexCrm\Modules\Organization\Contracts\MemberAuthority;
use App\Operations\CrmOperationIntentRepository;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Infrastructure\Queue\RemoveCompanyMemberWorker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class CompanyController
{
    public function __construct(
        private OrgHttpContext $context,
        private OrgRead $read,
        private OrgTransaction $transactions,
        private OrgDirectoryRepository $directory,
        private OrgDirectoryWriter $writer,
        private CompanyTreeService $companies,
        private OrgCommand $commands,
        private EtagPreconditionGuard $etags,
        private ThreePhaseSeatCustodyService $custody,
        private ControlPlaneClaims $claims,
        private OrgLocalPolicy $policy,
        private OrgOutbox $outbox,
        private UuidGenerator $uuids,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return new JsonResponse($this->read->page($request, $this->context->actor($request, 'org.company.view'), 'companies'));
    }

    public function tree(Request $request): JsonResponse
    {
        $this->context->actor($request, 'org.company.view');

        return new JsonResponse(['data' => $this->read->tree($request, 'companies')]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->context->actor($request, 'org.company.view');
        $receipt = $this->transactions->run(fn (): array => $this->receipt($request, OrgRequest::id($id)));

        return new JsonResponse($receipt['body'], 200, ['ETag' => $receipt['etag']]);
    }

    #[RequiresEntitlement('org.holding_mode')]
    public function store(Request $request): Response
    {
        $actor = $this->context->actor($request, 'org.company.create');
        $claims = $this->claims->capture($request);
        $data = OrgRequest::input($request, [
            'name' => 'required|string|max:200', 'kind' => 'required|in:legal_entity,branch', ...self::fields(),
        ]);
        new RussianCompanyRequisites($data['inn'] ?? null, $data['kpp'] ?? null, $data['ogrn'] ?? null);

        return $this->commands->companyCapacity(
            $request,
            $actor,
            $claims,
            $this->custody,
            function () use ($actor, $data): void {
                $this->policy->assertHolding($actor->accountId);
                $this->read->one('companies', $data['parent_id'] ?? $actor->companyId);
            },
            function (string $id, string $allocation) use ($request, $actor, $data): array {
                $node = $this->companies->createCompany($actor, $data['name'], $data['kind'], $data['parent_id'] ?? $actor->companyId,
                    $data['short_name'] ?? null, $data['inn'] ?? null, $data['kpp'] ?? null, $data['ogrn'] ?? null, companyId: $id, capacityAllocationRef: $allocation);

                return ['status' => 201, 'body' => $this->read->project($request, 'companies', [
                    'id' => $node->id, 'parent_id' => $node->parentCompanyId, 'path_ltree' => $node->path,
                    'kind' => $node->kind, 'name' => $node->name, 'short_name' => $node->shortName,
                    'is_holding_root' => $node->isHoldingRoot, 'is_primary' => $node->isPrimary, 'is_read_only' => false,
                ])];
            },
        );
    }

    public function update(Request $request, string $id): Response
    {
        $actor = $this->context->actor($request, 'org.company.edit');
        $id = OrgRequest::id($id);
        $data = OrgRequest::input($request, ['name' => 'sometimes|required|string|max:200', ...self::fields()]);
        if ($data === []) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }

        return $this->commands->local($request, $actor, function () use ($request, $actor, $id, $data): array {
            $current = $this->receipt($request, $id, lock: true);
            $this->etags->assertMatch($request->header('If-Match'), $current['etag']);
            if ($id !== $actor->companyId && $actor->companyMode !== 'holding_all') {
                throw OrganizationProblems::fromCode('tenant_scope_mismatch', 403);
            }
            if ($current['body']['is_read_only']) {
                throw OrganizationProblems::fromCode('company_read_only', 403);
            }
            $requisites = new RussianCompanyRequisites($data['inn'] ?? null, $data['kpp'] ?? null, $data['ogrn'] ?? null);
            $changes = array_intersect_key($data, array_flip(['name', 'short_name', 'inn', 'kpp', 'ogrn']));
            foreach (['inn', 'kpp', 'ogrn'] as $field) {
                if (array_key_exists($field, $changes)) {
                    $changes[$field] = $requisites->{$field};
                }
            }
            $move = array_key_exists('parent_id', $data) && $data['parent_id'] !== $current['body']['parent_id'];
            if ($move) {
                $this->companies->moveSubtree($actor, $id, $data['parent_id']);
            }
            if ($changes !== []) {
                $this->writer->updateCompany($id, $changes);
                if (!$move) {
                    $body = $current['body'];
                    $orgEpoch = $this->directory->hierarchyEpoch();
                    $this->outbox->publish($actor, new OrgDomainEvent($this->uuids->nextUuidV7(), 'org.company.updated',
                        new DateTimeImmutable(), 'org:company:'.$id, [
                            'company_id' => $id, 'parent_company_id' => $body['parent_id'], 'old_path' => $body['path_ltree'],
                            'new_path' => $body['path_ltree'], 'org_epoch' => $orgEpoch,
                        ]), $orgEpoch, $orgEpoch, $id);
                }
            }

            return $this->receipt($request, $id);
        });
    }

    public function addMember(Request $request, string $id, MemberAuthority $authority): Response
    {
        $id = OrgRequest::id($id);
        $actor = $this->context->actor($request, 'org.member.edit');
        $data = OrgRequest::input($request, ['user_id' => ['required', OrgRequest::UUID]]);
        if ($id !== $actor->companyId) {
            throw OrganizationProblems::fromCode('tenant_scope_mismatch', 403);
        }

        $authorize = $authority->prepare($request->attributes->get(AccessProof::REQUEST_ATTRIBUTE), 'org.member.edit', $data);

        return $this->commands->local($request, $actor, function () use ($id, $data): array {
            $company = $this->read->one('companies', $id, lock: true);
            if ($company['is_read_only']) {
                throw OrganizationProblems::fromCode('company_read_only', 403);
            }
            $this->writer->changeCompanyMembership($id, $data['user_id'], true);

            return ['status' => 204];
        }, authorize: $authorize);
    }

    public function removeMember(
        Request $request, string $id, MemberAuthority $authority, RemoveCompanyMemberAction $remove,
        CrmOperationIntentRepository $intents, RemoveCompanyMemberWorker $worker,
    ): Response {
        $actor = $this->context->actor($request, 'org.member.edit', spa: true);
        if (OrgRequest::id($id) !== $actor->companyId || $actor->companyMode !== 'scoped') {
            throw OrganizationProblems::fromCode('tenant_scope_mismatch', 403);
        }
        $data = OrgRequest::input($request, [
            'user_id' => ['required', OrgRequest::UUID], 'previewRef' => 'sometimes|required|regex:/\A[a-f0-9]{64}\z/',
        ]);
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $input = ['company' => $id, 'data' => $data, 'ifMatch' => $request->header('If-Match')];
        $key = OrgRequest::key($request);
        $user = $data['user_id'];
        $admit = $authority->prepare($proof, 'org.member.edit', ['user_id' => $user]);
        $this->transactions->run(fn () => $admit());
        $saved = $intents->replay($worker, $key, $input);
        if ($saved === null) {
            $decision = ['claims' => $this->claims->capture($request),
                'sessionEpoch' => $proof->sessionEpoch(), 'sessionKey' => $proof->sessionKey()];
            $preview = $this->transactions->run(fn () => $remove->preview(new MemberRemovalPreviewInput($user, 0), $decision));
            if (!$preview['canRemove']) {
                throw OrganizationProblems::fromCode($preview['reasons'][0], 403);
            }
            if (isset($data['previewRef']) || $input['ifMatch'] !== null) {
                $this->etags->assertMatch($input['ifMatch'], $preview['membershipETag']);
                if (!hash_equals($preview['previewRef'], $data['previewRef'] ?? '')) {
                    throw OrganizationProblems::fromCode('membership_changed', 412);
                }
            }
            $snapshot = $decision + ['user' => $user, 'version' => $preview['currentVersion'], 'previewRef' => $preview['previewRef']];
            $saved = $intents->enqueue($worker, $user, $key, $input, $snapshot, writeSubject: function () use ($admit, $remove, $snapshot, $actor, $user): void {
                $admit();
                $remove->validate(['payload' => $snapshot, 'actor_id' => $actor->actorId, 'subject_id' => $user]);
            });
        }
        $operation = $saved['operation_id'];
        $deadline = hrtime(true) + 300_000_000;
        while (hrtime(true) < $deadline && in_array($saved['state'], ['pending', 'submitting'], true)) {
            usleep(25000);
            $saved = $intents->read($worker, $operation) ?? throw OrganizationProblems::nodeNotFound();
        }
        $headers = ['Cache-Control' => 'no-store', 'FlexCrm-Operation-Id' => $operation];

        return match ($saved['state']) {
            'succeeded' => new Response('', 204, $headers),
            'failed', 'cancelled' => throw OrganizationProblems::fromCode('membership_changed', 412),
            default => new JsonResponse(['error_code' => 'org.command_in_progress', 'operationId' => $operation,
                'status' => 503, 'title' => 'Операция ожидает подтверждения.', 'type' => 'about:blank'], 503,
                $headers + ['Retry-After' => '1', 'Content-Type' => 'application/problem+json']),
        };
    }

    private function receipt(Request $request, string $id, bool $lock = false, int $status = 200): array
    {
        $row = $this->read->one('companies', $id, $lock);
        $body = $this->read->project($request, 'companies', $row);

        return ['status' => $status, 'body' => $body, 'etag' => $this->etags->tag($row['version'], $body)];
    }

    private static function fields(): array
    {
        return [
            'parent_id' => ['sometimes', 'nullable', OrgRequest::UUID], 'short_name' => 'sometimes|nullable|string|max:200',
            'inn' => 'sometimes|nullable|string|max:12', 'kpp' => 'sometimes|nullable|string|max:9',
            'ogrn' => 'sometimes|nullable|string|max:15',
        ];
    }
}
