<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Http\Controllers;

use DateTimeImmutable;
use FlexChassis\Kernel\Entitlements\RequiresEntitlement;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Contracts\CompanyTreeServiceInterface;
use FlexCrm\Modules\OrgStructure\Domain\OrgDomainEvent;
use FlexCrm\Modules\OrgStructure\Domain\RussianCompanyRequisites;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\OrgStructure\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\ControlPlaneClaims;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgCommand;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgHttpContext;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgLocalPolicy;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgProblem;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgRead;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgRequest;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Support\EtagPreconditionGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class CompanyController
{
    public function __construct(
        private OrgHttpContext $context,
        private OrgRead $read,
        private OrgTransactionPort $transactions,
        private PgConnectionResolver $connections,
        private CompanyTreeServiceInterface $companies,
        private OrgCommand $commands,
        private EtagPreconditionGuard $etags,
        private ControlPlaneIdentityWireClient $wire,
        private ControlPlaneClaims $claims,
        private OrgLocalPolicy $policy,
        private OrgOutboxPort $outbox,
        private UuidGeneratorPort $uuids,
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

        return $this->commands->remote(
            $request,
            $actor,
            fn (string $operation) => $this->wire->invoke('cp.quotas.acquire_capacity', $claims, $operation,
                ['metric_key' => 'org.companies.max', 'resource_id' => $operation, 'delta' => 1], $operation),
            function (array $reservation, string $id) use ($request, $actor, $data): array {
                $node = $this->companies->createCompany($actor, $data['name'], $data['kind'], $data['parent_id'] ?? $actor->companyId,
                    $data['short_name'] ?? null, $data['inn'] ?? null, $data['kpp'] ?? null, $data['ogrn'] ?? null, companyId: $id);

                return ['status' => 201, 'body' => $this->read->project($request, 'companies', [
                    'id' => $node->id, 'parent_id' => $node->parentCompanyId, 'path_ltree' => $node->path,
                    'kind' => $node->kind, 'name' => $node->name, 'short_name' => $node->shortName,
                    'is_holding_root' => $node->isHoldingRoot, 'is_primary' => $node->isPrimary, 'is_read_only' => false,
                ])];
            },
            function () use ($actor, $data): void {
                $this->policy->assertHolding($actor->accountId);
                $this->read->one('companies', $data['parent_id'] ?? $actor->companyId);
            },
        );
    }

    public function update(Request $request, string $id): Response
    {
        $actor = $this->context->actor($request, 'org.company.edit');
        $id = OrgRequest::id($id);
        $data = OrgRequest::input($request, ['name' => 'sometimes|required|string|max:200', ...self::fields()]);
        if ($data === []) {
            throw new OrgProblem('validation_failed', 422);
        }

        return $this->commands->local($request, $actor, function () use ($request, $actor, $id, $data): array {
            $current = $this->receipt($request, $id, lock: true);
            $this->etags->assertMatch($request->header('If-Match'), $current['etag']);
            if ($id !== $actor->companyId && $actor->companyMode !== 'holding_all') {
                throw new OrgProblem('tenant_scope_mismatch', 403);
            }
            if ($current['body']['is_read_only']) {
                throw new OrgProblem('company_read_only', 403);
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
                $db = $this->connections->connection();
                $db->table('org.org_companies')->where('id', $id)
                    ->update($changes + ['updated_at' => $db->raw("greatest(pg_catalog.clock_timestamp(), updated_at + interval '1 microsecond')")]);
                if (!$move) {
                    $body = $current['body'];
                    $orgEpoch = (int) $db->table('org.org_tree_meta')->where('id', 1)->value('hierarchy_epoch');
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

    public function addMember(Request $request, string $id): Response
    {
        return $this->member($request, $id, true);
    }

    public function removeMember(Request $request, string $id): Response
    {
        return $this->member($request, $id, false);
    }

    private function member(Request $request, string $id, bool $add): Response
    {
        $id = OrgRequest::id($id);
        $actor = $this->context->actor($request, 'org.member.edit');
        $data = OrgRequest::input($request, ['user_id' => ['required', OrgRequest::UUID]]);
        if ($id !== $actor->companyId) {
            throw new OrgProblem('tenant_scope_mismatch', 403);
        }

        return $this->commands->local($request, $actor, function () use ($id, $data, $add): array {
            $db = $this->connections->connection();
            $company = $this->read->one('companies', $id, lock: true);
            if ($company['is_read_only']) {
                throw new OrgProblem('company_read_only', 403);
            }
            $user = $db->table('org.org_users')->where('id', $data['user_id'])->whereNull('deleted_at')->first(['status', 'is_company_owner']);
            if ($user === null || ($add && $user->status !== 'active')) {
                throw new OrgProblem('resource_not_found', 404);
            }
            $key = ['company_id' => $id, 'user_id' => $data['user_id']];
            if ($add) {
                $db->table('org.org_company_members')->upsert($key + ['deleted_at' => null], ['company_id', 'user_id'], ['deleted_at']);
            } else {
                if ($user->is_company_owner) {
                    throw new OrgProblem('owner_membership_change_forbidden', 403);
                }
                $db->table('org.org_company_members')->where($key)->whereNull('deleted_at')->update(['deleted_at' => $db->raw('pg_catalog.clock_timestamp()')]);
            }

            return ['status' => 204];
        });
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
