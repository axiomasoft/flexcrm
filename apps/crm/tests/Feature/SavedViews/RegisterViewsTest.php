<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\SavedViews;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CompiledFilterQuery;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CursorPage;
use FlexCrm\Modules\SavedViews\Domain\Contracts\EntityFieldDefinition;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewEntityExecutor;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewExecutorRegistry;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemoryEntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemorySavedViewExecutorRegistry;
use FlexCrm\Modules\Tasks\Tests\Integration\CanonicalTaskHttpTestCase;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

require_once dirname(__DIR__, 5).'/modules/crm/Tasks/tests/Integration/CanonicalCreateTaskHttpTest.php';

#[Group('pg-integration')]
final class RegisterViewsTest extends CanonicalTaskHttpTestCase
{
    private const string SAVED_VIEWS_ENDPOINT = '/api/v1/views/saved-views';

    private string $otherActor;

    private string $pipelinesTable;

    private string $stagesTable;

    private string $dealsTable;

    private string $pipelineId;

    private string $stageId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->otherActor = UuidV7::generate();
        $this->foreignCompany = UuidV7::generate();

        $hasV2Sales = (bool) $this->admin->scalar("SELECT pg_catalog.to_regclass('sales.deals') IS NOT NULL", [], false);
        $this->pipelinesTable = $hasV2Sales ? 'sales.pipelines' : 'crm.crm_pipelines';
        $this->stagesTable = $hasV2Sales ? 'sales.stages' : 'crm.crm_stages';
        $this->dealsTable = $hasV2Sales ? 'sales.deals' : 'crm.crm_deals';

        $this->admin->transaction(function (): void {
            $this->bindFixtureScope($this->admin);
            $rootPath = (string) $this->admin->table('org.org_companies')
                ->where('id', $this->activeCompany)
                ->value('path');
            $foreignLabel = OrgIdentifier::companyLabel($this->foreignCompany);
            $this->admin->table('org.org_companies')->insertOrIgnore([
                'id' => $this->foreignCompany,
                'name' => 'Foreign F61 Co',
                'kind' => 'legal_entity',
                'is_holding_root' => false,
                'label' => $foreignLabel,
                'path' => ($rootPath !== '' ? $rootPath.'.' : '').$foreignLabel,
                'parent_company_id' => $this->activeCompany,
            ]);
            $this->admin->table('org.org_users')->insertOrIgnore([
                'id' => $this->otherActor,
                'email' => 'other-'.$this->otherActor.'@example.test',
                'full_name' => 'Other Manager',
                'is_company_owner' => false,
                'locale' => 'ru',
                'status' => 'active',
                'revocation_epoch' => 1,
            ]);
            $this->admin->table('org.org_company_members')->insertOrIgnore([
                'company_id' => $this->activeCompany,
                'user_id' => $this->otherActor,
            ]);
            $this->admin->table('access.acc_role_permissions')->where('role_id', self::ROLE)->delete();

            $this->pipelineId = UuidV7::generate();
            $this->admin->table($this->pipelinesTable)->insert([
                'id' => $this->pipelineId,
                'company_id' => $this->activeCompany,
                'entity_type' => 'deal',
                'code' => 'sv_test_'.substr($this->pipelineId, -6),
                'name' => 'SavedViews Pipeline',
                'is_default' => false,
                'transition_mode' => 'free',
                'default_currency' => 'RUB',
                'sort_order' => 10,
            ]);

            $this->stageId = UuidV7::generate();
            $this->admin->table($this->stagesTable)->insert([
                'id' => $this->stageId,
                'company_id' => $this->activeCompany,
                'pipeline_id' => $this->pipelineId,
                'code' => 'open_'.substr($this->stageId, -6),
                'name' => 'Open',
                'semantics' => 'open',
                'win_probability' => 20,
                'default_forecast_category' => 'pipeline',
                'sort_order' => 1,
            ]);
        });

        $this->ensureDealCatalogAndExecutorRegistered($hasV2Sales);
    }

    public function test_create_replay_list_execute_and_idempotency_conflict_for_saved_views(): void
    {
        $this->grantViewPermissions([
            'views.view.create' => ['default_mode' => 'read_write'],
            'views.view.read' => ['default_mode' => 'read_only'],
            'views.view.execute' => ['default_mode' => 'read_only'],
            'crm.deal.view' => [
                'default_mode' => 'read_only',
                'fields' => [
                    'title' => ['mode' => 'read_only'],
                    'status' => ['mode' => 'read_only'],
                    'amount_minor' => ['mode' => 'read_only'],
                ],
            ],
        ]);

        $matchingDealId = $this->insertDeal($this->activeCompany, 'Продажа Enterprise', 750000);
        $this->insertDeal($this->activeCompany, 'Внутренний проект', 120000);

        // Missing Idempotency-Key on POST /api/v1/views/saved-views -> 422
        $missingKey = $this->accessRequestWithoutIdempotencyKey('POST', self::SAVED_VIEWS_ENDPOINT, [
            'entityType' => 'sales.deal',
            'title' => 'No Key View',
        ]);
        self::assertSame(422, $missingKey->getStatusCode(), (string) $missingKey->getContent());

        // Unregistered entityType -> 422
        $badEntity = $this->accessRequest('POST', self::SAVED_VIEWS_ENDPOINT, [
            'entityType' => 'sales.unregistered_entity',
            'title' => 'Unknown Entity View',
        ], ['Idempotency-Key' => UuidV7::generate()]);
        self::assertSame(422, $badEntity->getStatusCode(), (string) $badEntity->getContent());

        // Valid create -> 201
        $idemKey = UuidV7::generate();
        $payload = [
            'entityType' => 'sales.deal',
            'title' => 'Мои сделки',
            'viewType' => 'list',
            'visibility' => 'private',
            'creatorTimezone' => 'Europe/Astrakhan',
            'filterAstJson' => '{"combinator":"and","items":[{"field":"title","op":"contains","value":"Продажа"}]}',
            'sortSpecJson' => '[]',
            'displayFields' => ['title', 'amount_minor'],
        ];
        $created = self::json(
            $this->accessRequest('POST', self::SAVED_VIEWS_ENDPOINT, $payload, ['Idempotency-Key' => $idemKey]),
            201,
        );
        self::assertNotEmpty($created['viewId']);
        self::assertSame('sales.deal', $created['entityType']);
        self::assertSame('Мои сделки', $created['title']);
        self::assertSame('list', $created['viewType']);
        self::assertSame('private', $created['visibility']);
        self::assertSame(1, $created['version']);

        // Replay with identical key and reordered payload keys -> 201 with same viewId and 0 extra rows
        $replayed = self::json(
            $this->accessRequest(
                'POST',
                self::SAVED_VIEWS_ENDPOINT,
                array_reverse($payload, true),
                ['Idempotency-Key' => $idemKey],
            ),
            201,
        );
        self::assertSame($created['viewId'], $replayed['viewId']);
        self::assertSame(1, $this->admin->table('views.saved_views')->where('company_id', $this->activeCompany)->count());

        // Same Idempotency-Key with different payload -> 409 idempotency_conflict and 0 extra rows
        $conflictRes = $this->accessRequest(
            'POST',
            self::SAVED_VIEWS_ENDPOINT,
            ['title' => 'Мои сделки · второй вариант'] + $payload,
            ['Idempotency-Key' => $idemKey],
        );
        $conflictBody = self::json($conflictRes, 409);
        self::assertSame('idempotency_conflict', $conflictBody['error_code']);
        self::assertSame(1, $this->admin->table('views.saved_views')->where('company_id', $this->activeCompany)->count());

        // List visible saved views -> 200
        $listed = self::json(
            $this->accessRequest('GET', self::SAVED_VIEWS_ENDPOINT.'?entityType=sales.deal&limit=25', raw: ''),
            200,
        );
        self::assertCount(1, $listed['items']);
        self::assertSame($created['viewId'], $listed['items'][0]['view_id']);
        self::assertSame('sales.deal', $listed['items'][0]['entity_type']);
        self::assertSame(self::ACTOR, $listed['items'][0]['owner_user_id']);
        self::assertNull($listed['nextCursor']);

        // Execute saved view WITHOUT Idempotency-Key (optional on execute) -> 200 with filtered row
        $executed = self::json(
            $this->accessRequestWithoutIdempotencyKey(
                'POST',
                self::SAVED_VIEWS_ENDPOINT.'/'.$created['viewId'].'/execute',
                ['limit' => 25],
            ),
            200,
        );
        self::assertSame($created['viewId'], $executed['viewId']);
        self::assertSame('sales.deal', $executed['entityType']);
        self::assertSame('list', $executed['viewType']);
        self::assertSame([], $executed['_fls_masked_fields']);
        self::assertCount(1, $executed['rows']);
        self::assertSame($matchingDealId, $executed['rows'][0]['id']);
        self::assertSame('Продажа Enterprise', $executed['rows'][0]['title']);

        // Fallback check: sales.deal.view also works when crm.deal.view is absent
        $this->grantViewPermissions([
            'views.view.execute' => ['default_mode' => 'read_only'],
            'sales.deal.view' => [
                'default_mode' => 'read_only',
                'fields' => [
                    'title' => ['mode' => 'read_only'],
                    'amount_minor' => ['mode' => 'read_only'],
                ],
            ],
        ]);
        $executedViaSalesPerm = self::json(
            $this->accessRequest(
                'POST',
                self::SAVED_VIEWS_ENDPOINT.'/'.$created['viewId'].'/execute',
                ['limit' => 25],
            ),
            200,
        );
        self::assertCount(1, $executedViaSalesPerm['rows']);
        self::assertSame($matchingDealId, $executedViaSalesPerm['rows'][0]['id']);
    }

    public function test_hidden_or_revoked_fls_field_returns_403_without_leaking_values_or_records(): void
    {
        $this->insertDeal($this->activeCompany, 'Секретная сделка 999', 888777);

        // 1. Actor lacking views.view.create -> 403 and zero writes
        $this->grantViewPermissions([
            'views.view.read' => ['default_mode' => 'read_only'],
            'crm.deal.view' => ['default_mode' => 'read_only'],
        ]);
        $noCreate = $this->accessRequest('POST', self::SAVED_VIEWS_ENDPOINT, [
            'entityType' => 'sales.deal',
            'title' => 'Forbidden Create',
            'filterAstJson' => '{}',
            'sortSpecJson' => '[]',
            'displayFields' => ['title'],
        ], ['Idempotency-Key' => UuidV7::generate()]);
        self::assertSame(403, $noCreate->getStatusCode(), (string) $noCreate->getContent());
        self::assertSame(0, $this->admin->table('views.saved_views')->where('company_id', $this->activeCompany)->count());

        // 2. Hidden field in filterAstJson on create -> 403, zero writes, no secret value leaked
        $this->grantViewPermissions([
            'views.view.create' => ['default_mode' => 'read_write'],
            'views.view.execute' => ['default_mode' => 'read_only'],
            'crm.deal.view' => [
                'default_mode' => 'read_only',
                'fields' => [
                    'title' => ['mode' => 'read_only'],
                    'amount_minor' => ['mode' => 'hidden'],
                ],
            ],
        ]);
        $hiddenOnCreate = $this->accessRequest('POST', self::SAVED_VIEWS_ENDPOINT, [
            'entityType' => 'sales.deal',
            'title' => 'Hidden Filter Attempt',
            'filterAstJson' => '{"combinator":"and","items":[{"field":"amount_minor","op":"gte","value":888777}]}',
            'sortSpecJson' => '[]',
            'displayFields' => ['title'],
        ], ['Idempotency-Key' => UuidV7::generate()]);
        self::assertSame(403, $hiddenOnCreate->getStatusCode(), (string) $hiddenOnCreate->getContent());
        self::assertStringNotContainsString('888777', (string) $hiddenOnCreate->getContent());
        self::assertSame(0, $this->admin->table('views.saved_views')->where('company_id', $this->activeCompany)->count());

        // 3. Create with allowed amount_minor, then revoke amount_minor to hidden -> execute MUST return 403 without leaking values or rows!
        $this->grantViewPermissions([
            'views.view.create' => ['default_mode' => 'read_write'],
            'views.view.execute' => ['default_mode' => 'read_only'],
            'crm.deal.view' => [
                'default_mode' => 'read_only',
                'fields' => [
                    'title' => ['mode' => 'read_only'],
                    'amount_minor' => ['mode' => 'read_only'],
                ],
            ],
        ]);
        $created = self::json($this->accessRequest('POST', self::SAVED_VIEWS_ENDPOINT, [
            'entityType' => 'sales.deal',
            'title' => 'Крупные сделки',
            'viewType' => 'list',
            'visibility' => 'private',
            'filterAstJson' => '{"combinator":"and","items":[{"field":"amount_minor","op":"gte","value":500000}]}',
            'sortSpecJson' => '[]',
            'displayFields' => ['title', 'amount_minor'],
        ], ['Idempotency-Key' => UuidV7::generate()]), 201);

        $beforeRevoke = self::json(
            $this->accessRequest('POST', self::SAVED_VIEWS_ENDPOINT.'/'.$created['viewId'].'/execute', ['limit' => 25]),
            200,
        );
        self::assertCount(1, $beforeRevoke['rows']);

        // Revoke amount_minor to hidden
        $this->grantViewPermissions([
            'views.view.execute' => ['default_mode' => 'read_only'],
            'crm.deal.view' => [
                'default_mode' => 'read_only',
                'fields' => [
                    'title' => ['mode' => 'read_only'],
                    'amount_minor' => ['mode' => 'hidden'],
                ],
            ],
        ]);
        $afterRevoke = $this->accessRequest(
            'POST',
            self::SAVED_VIEWS_ENDPOINT.'/'.$created['viewId'].'/execute',
            ['limit' => 25],
        );
        self::assertSame(403, $afterRevoke->getStatusCode(), (string) $afterRevoke->getContent());
        $rawError = (string) $afterRevoke->getContent();
        self::assertStringNotContainsString('500000', $rawError);
        self::assertStringNotContainsString('888777', $rawError);
        self::assertStringNotContainsString('Секретная сделка 999', $rawError);

        // 4. Both crm.deal.view and sales.deal.view absent -> fail-closed 403
        $this->grantViewPermissions([
            'views.view.execute' => ['default_mode' => 'read_only'],
        ]);
        $noEntityView = $this->accessRequest(
            'POST',
            self::SAVED_VIEWS_ENDPOINT.'/'.$created['viewId'].'/execute',
            ['limit' => 25],
        );
        self::assertSame(403, $noEntityView->getStatusCode(), (string) $noEntityView->getContent());
    }

    public function test_private_view_isolation_and_foreign_tenant_404(): void
    {
        $this->grantViewPermissions([
            'views.view.create' => ['default_mode' => 'read_write'],
            'views.view.read' => ['default_mode' => 'read_only'],
            'views.view.execute' => ['default_mode' => 'read_only'],
            'crm.deal.view' => [
                'default_mode' => 'read_only',
                'fields' => ['title' => ['mode' => 'read_only']],
            ],
        ]);

        // Own private view
        $own = self::json($this->accessRequest('POST', self::SAVED_VIEWS_ENDPOINT, [
            'entityType' => 'sales.deal',
            'title' => 'Мой личный вид',
            'visibility' => 'private',
            'filterAstJson' => '{}',
            'sortSpecJson' => '[]',
            'displayFields' => ['title'],
        ], ['Idempotency-Key' => UuidV7::generate()]), 201);

        // Another user's private view in the same company + a foreign company's view
        $otherUsersPrivateViewId = UuidV7::generate();
        $foreignCompanyViewId = UuidV7::generate();
        $this->admin->transaction(function () use ($otherUsersPrivateViewId, $foreignCompanyViewId): void {
            $this->bindFixtureScope($this->admin);
            $this->admin->table('views.saved_views')->insert([
                [
                    'id' => $otherUsersPrivateViewId,
                    'company_id' => $this->activeCompany,
                    'entity_type' => 'sales.deal',
                    'owner_user_id' => $this->otherActor,
                    'title' => 'Чужой приватный вид',
                    'view_type' => 'list',
                    'visibility' => 'private',
                    'creator_timezone' => 'UTC',
                    'filter_ast' => '{}',
                    'sort_spec' => '[]',
                    'display_fields' => '["title"]',
                    'version' => 1,
                ],
                [
                    'id' => $foreignCompanyViewId,
                    'company_id' => $this->foreignCompany,
                    'entity_type' => 'sales.deal',
                    'owner_user_id' => self::ACTOR,
                    'title' => 'Вид чужой компании',
                    'view_type' => 'list',
                    'visibility' => 'private',
                    'creator_timezone' => 'UTC',
                    'filter_ast' => '{}',
                    'sort_spec' => '[]',
                    'display_fields' => '["title"]',
                    'version' => 1,
                ],
            ]);
        });

        // List excludes both other user's private view AND foreign company's view
        $list = self::json(
            $this->accessRequest('GET', self::SAVED_VIEWS_ENDPOINT.'?entityType=sales.deal', raw: ''),
            200,
        );
        $ids = array_column($list['items'], 'view_id');
        self::assertSame([$own['viewId']], $ids);
        self::assertNotContains($otherUsersPrivateViewId, $ids);
        self::assertNotContains($foreignCompanyViewId, $ids);

        // Executing another user's private view -> 404 (RLS anti-oracle)
        $otherPrivateExec = $this->accessRequest(
            'POST',
            self::SAVED_VIEWS_ENDPOINT.'/'.$otherUsersPrivateViewId.'/execute',
            ['limit' => 25],
        );
        self::assertSame(404, $otherPrivateExec->getStatusCode(), (string) $otherPrivateExec->getContent());

        // Executing a foreign tenant/company view -> 404
        $foreignExec = $this->accessRequest(
            'POST',
            self::SAVED_VIEWS_ENDPOINT.'/'.$foreignCompanyViewId.'/execute',
            ['limit' => 25],
        );
        self::assertSame(404, $foreignExec->getStatusCode(), (string) $foreignExec->getContent());
    }

    public function test_sales_executor_applies_prepared_owner_condition_and_stage_scope(): void
    {
        $this->grantViewPermissions([
            'views.view.create' => ['default_mode' => 'read_write'],
            'views.view.read' => ['default_mode' => 'read_only'],
            'views.view.execute' => ['default_mode' => 'read_only'],
            'crm.deal.view' => ['default_mode' => 'read_only'],
        ]);
        $this->scopeGrant('crm.deal.view', 'company', ['task_assignee_only' => true], [
            'default' => ['visible_stages' => [$this->stageId]],
        ]);

        $ownVisible = $this->insertDeal($this->activeCompany, 'Allowed owner and stage', 100, self::ACTOR, $this->stageId);
        $this->insertDeal($this->activeCompany, 'Foreign owner same stage', 200, $this->otherActor, $this->stageId);
        $otherStage = UuidV7::generate();
        $this->admin->table($this->stagesTable)->insert([
            'id' => $otherStage, 'company_id' => $this->activeCompany, 'pipeline_id' => $this->pipelineId,
            'code' => 'other_'.substr($otherStage, -6), 'name' => 'Other', 'semantics' => 'open',
            'win_probability' => 20, 'default_forecast_category' => 'pipeline', 'sort_order' => 2,
        ]);
        $this->insertDeal($this->activeCompany, 'Allowed owner hidden stage', 300, self::ACTOR, $otherStage);

        $created = self::json($this->accessRequest('POST', self::SAVED_VIEWS_ENDPOINT, [
            'entityType' => 'sales.deal', 'title' => 'Scoped deals', 'visibility' => 'private',
            'filterAstJson' => '{}', 'sortSpecJson' => '[]', 'displayFields' => ['title'],
        ], ['Idempotency-Key' => UuidV7::generate()]), 201);
        $executed = self::json($this->accessRequestWithoutIdempotencyKey(
            'POST', self::SAVED_VIEWS_ENDPOINT.'/'.$created['viewId'].'/execute', ['limit' => 25],
        ), 200);

        self::assertSame([$ownVisible], array_column($executed['rows'], 'id'));
        self::assertStringNotContainsString('Foreign owner same stage', json_encode($executed, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('Allowed owner hidden stage', json_encode($executed, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, array<string, mixed>> $permissionsWithPolicies
     */
    private function grantViewPermissions(array $permissionsWithPolicies): void
    {
        $this->admin->transaction(function (): void {
            $this->bindFixtureScope($this->admin);
            $this->admin->table('access.acc_role_permissions')->where('role_id', self::ROLE)->delete();
        });
        foreach ($permissionsWithPolicies as $perm => $fieldPolicy) {
            $this->taskGrant($perm, $fieldPolicy);
        }
        $this->admin->table('access.active_role_sessions')->where('active_role_id', self::ROLE)->update([
            'bound_role_revision' => $this->admin->table('access.roles')->where('id', self::ROLE)->value('role_revision'),
        ]);
    }

    private function scopeGrant(string $permission, string $dataScope, array $condition, array $stageScope): void
    {
        $this->admin->table('access.role_permissions')->where('permission_key', $permission)->where('role_id', self::ROLE)->update([
            'data_scope' => $dataScope,
            'condition_json' => json_encode((object) $condition, JSON_THROW_ON_ERROR),
            'stage_scope_json' => json_encode((object) $stageScope, JSON_THROW_ON_ERROR),
        ]);
    }

    private function insertDeal(string $companyId, string $title, int $amountMinor, ?string $ownerId = null, ?string $stageId = null): string
    {
        $id = UuidV7::generate();
        $this->admin->table($this->dealsTable)->insert([
            'id' => $id,
            'company_id' => $companyId,
            'pipeline_id' => $this->pipelineId,
            'stage_id' => $stageId ?? $this->stageId,
            'status' => 'open',
            'title' => $title,
            'currency' => 'RUB',
            'amount_minor' => $amountMinor,
            'owner_id' => $ownerId ?? self::ACTOR,
            'version' => 1,
        ]);

        return $id;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $headers
     */
    private function accessRequestWithoutIdempotencyKey(
        string $method,
        string $path,
        array $input = [],
        array $headers = [],
    ): Response {
        $request = Request::create(
            $path,
            $method,
            server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: json_encode((object) $input, JSON_THROW_ON_ERROR),
        );
        $request->headers->add($headers);
        $request->headers->remove('Idempotency-Key');

        $session = $this->admin->table('access.acc_active_role_sessions')->where('principal_id', self::ACTOR)
            ->where('active_role_id', self::ROLE)->first();
        $revision = (int) $this->admin->table('access.acc_roles')->where('id', self::ROLE)->value('role_revision');
        $epoch = (int) $this->admin->table('access.acc_epoch_fence')->where('principal_type', 'user')
            ->where('principal_id', self::ACTOR)->where('company_id', $this->activeCompany)->value('access_epoch');
        $permissions = $this->admin->table('access.acc_role_permissions')->where('role_id', self::ROLE)
            ->where('effect', 'allow')->pluck('permission_key')->all();

        $request->attributes->set(OrgAccessProof::class, new OrgAccessProof(
            $this->accountId,
            $this->activeCompany,
            self::ACTOR,
            self::ROLE,
            'spa',
            self::ACTOR,
            $epoch,
            1,
            $this->epoch(),
            $permissions,
            sessionEpoch: (int) $session->session_epoch,
            roleRevision: $revision,
            sessionKey: $session->session_key,
        ));

        return $this->dispatch($request, $this->tenantSelection(self::ACTOR, $this->activeCompany));
    }

    private function ensureDealCatalogAndExecutorRegistered(bool $hasV2Sales): void
    {
        $dealType = EntityTypeKey::fromString('sales.deal');
        /** @var InMemoryEntityFieldCatalog $catalog */
        $catalog = $this->app->make(InMemoryEntityFieldCatalog::class);
        if ($catalog->tableFor($dealType) === null) {
            $catalog->registerEntity(
                $dealType,
                $this->dealsTable,
                [
                    new EntityFieldDefinition('title', 'title', 'text'),
                    new EntityFieldDefinition('status', 'status', 'text'),
                    new EntityFieldDefinition('amount_minor', 'amount_minor', 'bigint'),
                    new EntityFieldDefinition('currency', 'currency', 'text'),
                ],
            );
        }

        if ($hasV2Sales) {
            $this->app->make(TenantSqlGuard::class)->register('tenant', 'sales', 'deals', 'company_id');
        }

        /** @var SavedViewExecutorRegistry $registry */
        $registry = $this->app->make(SavedViewExecutorRegistry::class);
        try {
            $registry->resolve($dealType);

            return;
        } catch (DomainProblem) {
            // Register fallback PG executor when SalesSavedViewEntityExecutor is not yet bound.
        }

        $port = $this->app->make(ScopedDatabasePort::class);
        $fallbackExecutor = new class($port) implements SavedViewEntityExecutor {
            public function __construct(private readonly ScopedDatabasePort $dbPort) {}

            public function supports(EntityTypeKey $entityType): bool
            {
                return $entityType->value === 'sales.deal';
            }

            public function execute(
                EntityTypeKey $entityType,
                CompiledFilterQuery $compiledQuery,
                CursorPage $page,
                OperationContext $ctx,
            ): array {
                $orderedBindings = [];
                $positionalSql = (string) preg_replace_callback(
                    '/\$(\d+)/',
                    static function (array $matches) use ($compiledQuery, &$orderedBindings): string {
                        $idx = ((int) $matches[1]) - 1;
                        $orderedBindings[] = $compiledQuery->bindings[$idx] ?? null;

                        return '?';
                    },
                    $compiledQuery->sql,
                );

                $rows = $this->dbPort->run(fn (): array => $this->dbPort->connection()->select($positionalSql, $orderedBindings, false));
                $normalized = [];
                foreach ($rows as $row) {
                    $normalized[] = is_object($row) ? get_object_vars($row) : (array) $row;
                }

                return [
                    'rows' => $normalized,
                    'next_cursor' => null,
                ];
            }
        };

        if ($registry instanceof InMemorySavedViewExecutorRegistry) {
            $registry->register($fallbackExecutor);
        } else {
            $this->app->singleton(SavedViewExecutorRegistry::class, static fn (): SavedViewExecutorRegistry => new InMemorySavedViewExecutorRegistry([$fallbackExecutor]));
        }
    }
}
