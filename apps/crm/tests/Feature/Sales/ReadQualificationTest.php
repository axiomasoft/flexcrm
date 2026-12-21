<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Sales;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\SalesSavedViewEntityExecutor;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewEntityExecutor;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewExecutorRegistry;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemoryEntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Infrastructure\SavedViewsModuleManifest;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Tests\CrmCore\Feature\AccessControl\AccessHttpPostgresTestCase;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__).'/AccessControl/RoleAntiEscalationGuardTest.php';

#[Group('pg-integration')]
final class ReadQualificationTest extends AccessHttpPostgresTestCase
{
    private string $requestPipelineId;
    private string $requestFirstStageId;
    private string $leadPipelineId;
    private string $dealPipelineId;

    protected function entitlementPolicy(): SnapshotPolicy
    {
        return new SnapshotPolicy('active', 'none', 'holding', null, [
            'base:plan' => ['state' => 'active', 'plan_version' => 'enterprise@1'],
        ], [
            'org.holding_mode' => true,
        ], [
            'org.departments.max' => $this->departmentQuota(),
            'org.seats.max' => $this->seatQuota(),
            'crm.contacts.max' => '100',
            'crm.deals.max' => '100',
            'crm.pipelines.max' => '100',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $canonical = new JcsCanonicalizer();
        $pair = sodium_crypto_sign_keypair();
        $payload = [
            'schema_version' => 2,
            'key_id' => 'f61-fixture',
            'account_id' => self::ACCOUNT,
            'policy_epoch' => 1,
            'billing_state' => 'active',
            'base_plan' => ['purchased_seats' => 10],
            'features' => ['org.holding_mode' => true],
            'limits' => [
                'org.departments.max' => (int) $this->departmentQuota(),
                'org.seats.max' => (int) $this->seatQuota(),
                'crm.contacts.max' => 100,
                'crm.deals.max' => 100,
                'crm.pipelines.max' => 100,
            ],
            'expires_at' => gmdate('c', time() + 300),
            'stale_until' => gmdate('c', time() + 600),
        ];
        $signature = sodium_crypto_sign_detached(
            SignedTariffGate::SNAPSHOT_DOMAIN_PREFIX.$canonical->canonicalizeValue($payload),
            sodium_crypto_sign_secretkey($pair),
        );
        $payload['signature_ed25519'] = sodium_bin2base64($signature, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $gate = new SignedTariffGate(
            ['f61-fixture' => sodium_crypto_sign_publickey($pair)],
            static fn (string $account): string => $account === self::ACCOUNT ? $canonical->canonicalizeValue($payload) : '',
        );
        sodium_memzero($pair);
        $this->app->instance(TariffGatePort::class, $gate);
        $this->app->instance(SignedTariffGate::class, $gate);
        $this->controlPlane(static fn (): array => throw new \LogicException('Unplanned identity Wire lookup.'));
        [$this->requestPipelineId, $this->requestFirstStageId] = $this->seedSalesPipeline('request');
        [$this->leadPipelineId] = $this->seedSalesPipeline('lead');
        [$this->dealPipelineId] = $this->seedSalesPipeline('deal');
    }

    public function test_qualification_queue_lists_requests_with_keyset_pagination_filters_and_meta(): void
    {
        $this->setGrants([
            'sales.request.view',
            'sales.request.create',
            'sales.request.edit',
            'sales.deal.create',
            'sales.pipeline.manage',
            'sales.conversation.edit',
        ]);

        $r1 = self::json($this->accessRequest('POST', '/api/v1/crm/requests', [
            'subject' => 'Alpha CRM rollout',
            'intake_channel' => 'web_form',
            'requester_name' => 'Ivan Petrov',
            'requester_company_name' => 'Alpha LLC',
            'pipeline_id' => $this->requestPipelineId,
        ]), 201)['data'];
        $r2 = self::json($this->accessRequest('POST', '/api/v1/crm/requests', [
            'subject' => 'Beta support request',
            'intake_channel' => 'email',
            'requester_name' => 'Maria Sidorova',
            'pipeline_id' => $this->requestPipelineId,
        ]), 201)['data'];
        $r3 = self::json($this->accessRequest('POST', '/api/v1/crm/requests', [
            'subject' => 'Gamma consultation',
            'intake_channel' => 'email',
            'requester_name' => 'Oleg Smirnov',
            'pipeline_id' => $this->requestPipelineId,
        ]), 201)['data'];

        $page1 = self::json($this->accessRequest('GET', '/api/v1/crm/requests?limit=2'), 200);
        self::assertCount(2, $page1['data']);
        self::assertSame([$r1['id'], $r2['id']], array_column($page1['data'], 'id'));
        self::assertSame('graceful_drain', $page1['meta']['lead_mode']);
        self::assertTrue($page1['meta']['can_manage_lead_mode']);
        self::assertTrue($page1['meta']['can_create_request']);
        self::assertTrue($page1['meta']['can_claim_conversation']);
        self::assertSame($r2['id'], $page1['meta']['next_cursor']);
        foreach ($page1['data'] as $row) {
            self::assertTrue($row['canConvert']);
            self::assertSame('deal', $row['conversionTarget']);
            self::assertNull($row['sourceRef']);
        }

        $page2 = self::json($this->accessRequest('GET', '/api/v1/crm/requests?limit=2&after='.$page1['meta']['next_cursor']), 200);
        self::assertSame([$r3['id']], array_column($page2['data'], 'id'));
        self::assertNull($page2['meta']['next_cursor']);

        $byChannel = self::json($this->accessRequest('GET', '/api/v1/crm/requests?intake_channel=email'), 200);
        self::assertSame([$r2['id'], $r3['id']], array_column($byChannel['data'], 'id'));

        $bySearch = self::json($this->accessRequest('GET', '/api/v1/crm/requests?search=Maria'), 200);
        self::assertSame([$r2['id']], array_column($bySearch['data'], 'id'));

        $byStage = self::json($this->accessRequest('GET', '/api/v1/crm/requests?'.http_build_query([
            'status' => 'new',
            'pipeline_id' => $this->requestPipelineId,
            'stage_id' => $this->requestFirstStageId,
            'owner_id' => self::ACTOR,
        ])), 200);
        self::assertCount(3, $byStage['data']);

        self::assertSame(422, $this->accessRequest('GET', '/api/v1/crm/requests?limit=51')->getStatusCode());
        self::assertSame(422, $this->accessRequest('GET', '/api/v1/crm/requests?limit=0')->getStatusCode());
        self::assertSame(422, $this->accessRequest('GET', '/api/v1/crm/requests?after=not-a-uuid')->getStatusCode());
        self::assertSame(422, $this->accessRequest('GET', '/api/v1/crm/requests?unknown_param=1')->getStatusCode());
    }

    public function test_source_ref_projects_visible_conversation_and_rejects_foreign_or_missing(): void
    {
        $this->setGrants([
            'sales.request.view',
            'sales.request.create',
            'sales.conversation.edit' => ['data_scope' => 'own'],
        ]);

        $ownConversationId = $this->insertConversation(self::COMPANY, self::ACTOR);
        $sameTenantForeignConversationId = $this->insertConversation(self::COMPANY, UuidV7::generate());
        $foreignConversationId = $this->insertConversation($this->foreignCompany);

        $created = self::json($this->accessRequest('POST', '/api/v1/crm/requests', [
            'subject' => 'Inbound thread request',
            'intake_channel' => 'messenger',
            'pipeline_id' => $this->requestPipelineId,
            'sourceRef' => ['type' => 'conversation', 'id' => $ownConversationId],
        ]), 201)['data'];

        self::assertSame(['type' => 'conversation', 'id' => $ownConversationId], $created['sourceRef']);

        $fetched = self::json($this->accessRequest('GET', '/api/v1/crm/requests/'.$created['id']), 200)['data'];
        self::assertSame(['type' => 'conversation', 'id' => $ownConversationId], $fetched['sourceRef']);

        $listed = self::json($this->accessRequest('GET', '/api/v1/crm/requests'), 200)['data'];
        self::assertCount(1, $listed);
        self::assertSame(['type' => 'conversation', 'id' => $ownConversationId], $listed[0]['sourceRef']);

        $countBefore = $this->admin->table('crm.crm_requests')->where('company_id', self::COMPANY)->count();

        $foreignResp = $this->accessRequest('POST', '/api/v1/crm/requests', [
            'subject' => 'Cross-tenant probe',
            'intake_channel' => 'messenger',
            'pipeline_id' => $this->requestPipelineId,
            'sourceRef' => ['type' => 'conversation', 'id' => $foreignConversationId],
        ]);
        self::assertSame(404, $foreignResp->getStatusCode());

        $sameTenantForeignResp = $this->accessRequest('POST', '/api/v1/crm/requests', [
            'subject' => 'Same tenant conversation probe',
            'intake_channel' => 'messenger',
            'pipeline_id' => $this->requestPipelineId,
            'sourceRef' => ['type' => 'conversation', 'id' => $sameTenantForeignConversationId],
        ]);
        self::assertSame(404, $sameTenantForeignResp->getStatusCode());

        $missingResp = $this->accessRequest('POST', '/api/v1/crm/requests', [
            'subject' => 'Missing conversation probe',
            'intake_channel' => 'messenger',
            'pipeline_id' => $this->requestPipelineId,
            'sourceRef' => ['type' => 'conversation', 'id' => UuidV7::generate()],
        ]);
        self::assertSame(404, $missingResp->getStatusCode());

        self::assertSame($countBefore, $this->admin->table('crm.crm_requests')->where('company_id', self::COMPANY)->count());
    }

    public function test_lead_mode_transitions_and_403_without_pipeline_manage(): void
    {
        $this->setGrants(['sales.request.view', 'sales.request.create', 'sales.request.edit', 'sales.lead.create', 'sales.lead.view', 'sales.deal.create']);

        $denied = $this->accessRequest('PUT', '/api/v1/crm/settings/lead-mode', ['mode' => 'enabled']);
        self::assertSame(403, $denied->getStatusCode());

        $beforeMeta = self::json($this->accessRequest('GET', '/api/v1/crm/requests'), 200)['meta'];
        self::assertFalse($beforeMeta['can_manage_lead_mode']);

        $this->setGrants([
            'sales.request.view',
            'sales.request.create',
            'sales.request.edit',
            'sales.lead.create',
            'sales.lead.view',
            'sales.deal.create',
            'sales.pipeline.manage',
        ]);

        $enabled = self::json($this->accessRequest('PUT', '/api/v1/crm/settings/lead-mode', ['mode' => 'enabled']), 200)['data'];
        self::assertTrue($enabled['enabled']);
        self::assertSame(0, $enabled['open_legacy_leads_count']);

        $req = self::json($this->accessRequest('POST', '/api/v1/crm/requests', [
            'subject' => 'Classic mode request',
            'intake_channel' => 'manual',
            'pipeline_id' => $this->requestPipelineId,
        ]), 201)['data'];

        $queueEnabled = self::json($this->accessRequest('GET', '/api/v1/crm/requests'), 200);
        self::assertSame('enabled', $queueEnabled['meta']['lead_mode']);
        self::assertTrue($queueEnabled['meta']['can_manage_lead_mode']);
        self::assertSame($req['id'], $queueEnabled['data'][0]['id']);
        self::assertSame('lead', $queueEnabled['data'][0]['conversionTarget']);

        $legacyLead = self::json($this->accessRequest('POST', '/api/v1/crm/leads', [
            'title' => 'Legacy open lead',
            'pipeline_id' => $this->leadPipelineId,
        ]), 201)['data'];

        $drained = self::json($this->accessRequest('PUT', '/api/v1/crm/settings/lead-mode', ['mode' => 'graceful_drain']), 200)['data'];
        self::assertFalse($drained['enabled']);
        self::assertSame(1, $drained['open_legacy_leads_count']);

        // Legacy leads remain readable during graceful_drain.
        self::assertSame($legacyLead['id'], self::json($this->accessRequest('GET', '/api/v1/crm/leads/'.$legacyLead['id']), 200)['data']['id']);

        $queueDrained = self::json($this->accessRequest('GET', '/api/v1/crm/requests'), 200);
        self::assertSame('graceful_drain', $queueDrained['meta']['lead_mode']);
        self::assertSame(1, $queueDrained['meta']['open_legacy_leads_count']);
        self::assertSame('deal', $queueDrained['data'][0]['conversionTarget']);
    }

    public function test_direct_conversion_works_without_crm_lead_create_in_graceful_drain_and_via_lead_without_deal_create(): void
    {
        // Step 1: graceful_drain without crm.lead.create -> direct request -> deal must succeed.
        $this->setGrants([
            'sales.request.view',
            'sales.request.create',
            'sales.request.edit',
            'sales.deal.create',
            'sales.deal.view',
            'crm.company.create',
            'crm.contact.create',
        ]);

        $directReq = self::json($this->accessRequest('POST', '/api/v1/crm/requests', [
            'subject' => 'Direct deal request',
            'intake_channel' => 'web_form',
            'pipeline_id' => $this->requestPipelineId,
        ]), 201)['data'];

        $queue = self::json($this->accessRequest('GET', '/api/v1/crm/requests'), 200);
        self::assertTrue($queue['data'][0]['canConvert']);
        self::assertSame('deal', $queue['data'][0]['conversionTarget']);

        $convertedDirect = self::json($this->accessRequest(
            'POST',
            '/api/v1/crm/requests/'.$directReq['id'].'/convert',
            ['version' => $directReq['version'], 'title' => 'Direct Deal'],
        ), 200)['data'];
        self::assertSame('deal', $convertedDirect['entity_type']);
        $dealRow = $this->admin->table('crm.crm_deals')->where('id', $convertedDirect['entity_id'])->sole();
        self::assertSame($directReq['id'], $dealRow->source_request_id);

        // Step 2: enabled lead mode with crm.lead.create and WITHOUT crm.deal.create -> request -> lead must succeed.
        $this->setGrants(['sales.pipeline.manage']);
        self::json($this->accessRequest('PUT', '/api/v1/crm/settings/lead-mode', ['mode' => 'enabled']), 200);

        $this->setGrants([
            'sales.request.view',
            'sales.request.create',
            'sales.request.edit',
            'sales.lead.create',
            'sales.lead.view',
        ]);

        $leadReq = self::json($this->accessRequest('POST', '/api/v1/crm/requests', [
            'subject' => 'Lead path request',
            'intake_channel' => 'email',
            'pipeline_id' => $this->requestPipelineId,
        ]), 201)['data'];

        $convertedLead = self::json($this->accessRequest(
            'POST',
            '/api/v1/crm/requests/'.$leadReq['id'].'/convert',
            ['version' => $leadReq['version'], 'title' => 'Qualified Lead'],
        ), 200)['data'];
        self::assertSame('lead', $convertedLead['entity_type']);
        $leadRow = $this->admin->table('crm.crm_leads')->where('id', $convertedLead['entity_id'])->sole();
        self::assertSame($leadReq['id'], $leadRow->source_request_id);
    }

    public function test_double_conversion_replays_200_with_same_key_and_returns_409_with_new_key(): void
    {
        $this->setGrants([
            'sales.request.view',
            'sales.request.create',
            'sales.request.edit',
            'sales.deal.create',
            'sales.deal.view',
        ]);

        $req = self::json($this->accessRequest('POST', '/api/v1/crm/requests', [
            'subject' => 'Idempotent convert target',
            'intake_channel' => 'api',
            'pipeline_id' => $this->requestPipelineId,
        ]), 201)['data'];

        $path = '/api/v1/crm/requests/'.$req['id'].'/convert';
        $key = 'convert-req-key-1';

        $first = self::json($this->accessRequest(
            'POST',
            $path,
            headers: ['Idempotency-Key' => $key],
            raw: '{"version":1,"title":"Single Deal"}',
        ), 200)['data'];
        self::assertSame('deal', $first['entity_type']);

        // Same key + canonically identical JSON -> 200 replay with identical receipt.
        $replay = self::json($this->accessRequest(
            'POST',
            $path,
            headers: ['Idempotency-Key' => $key],
            raw: '{"title":"Single Deal", "version":1}',
        ), 200)['data'];
        self::assertSame($first, $replay);

        // Same key + different body -> 409 idempotency_key_conflict.
        $sameKeyDifferentBody = $this->accessRequest(
            'POST',
            $path,
            headers: ['Idempotency-Key' => $key],
            raw: '{"version":1,"title":"Different Title"}',
        );
        self::assertSame(409, $sameKeyDifferentBody->getStatusCode());

        // New key after conversion -> 409 request_already_converted.
        $newKey = $this->accessRequest(
            'POST',
            $path,
            headers: ['Idempotency-Key' => 'convert-req-key-2'],
            raw: '{"version":1,"title":"Single Deal"}',
        );
        self::assertSame(409, $newKey->getStatusCode());
        self::assertSame('sales.request_already_converted', self::json($newKey, 409)['error_code']);

        // Exactly one deal created, and re-reading the request reveals the linked deal.
        self::assertSame(1, $this->admin->table('crm.crm_deals')->where('source_request_id', $req['id'])->count());
        $reread = self::json($this->accessRequest('GET', '/api/v1/crm/requests/'.$req['id']), 200)['data'];
        self::assertSame('converted', $reread['status']);
        self::assertSame($first['entity_id'], $reread['converted_deal_id']);
    }

    public function test_fls_anti_oracle_rejects_hidden_or_masked_filter_fields_with_403_before_sql(): void
    {
        $this->setGrants(['sales.request.create']);
        self::json($this->accessRequest('POST', '/api/v1/crm/requests', [
            'subject' => 'Secret channel inquiry',
            'intake_channel' => 'email',
            'requester_name' => 'ivan@example.test',
            'pipeline_id' => $this->requestPipelineId,
        ]), 201);

        $this->setGrants([
            'sales.request.view' => [
                'field_policy' => [
                    'default_mode' => 'read_only',
                    'fields' => [
                        'intake_channel' => ['mode' => 'hidden'],
                        'requester_name' => ['mode' => 'masked', 'mask_strategy' => 'email_domain'],
                    ],
                ],
            ],
        ]);

        $requestTableQueries = 0;
        $this->app['events']->listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$requestTableQueries): void {
            if ($query->connectionName === 'tenant' && (str_contains($query->sql, 'crm_requests') || str_contains($query->sql, 'sales.requests'))) {
                $requestTableQueries++;
            }
        });

        // Hidden field filter -> 403 BEFORE SQL.
        $hiddenFilter = $this->accessRequest('GET', '/api/v1/crm/requests?intake_channel=email');
        self::assertSame(403, $hiddenFilter->getStatusCode());
        self::assertSame('sales.fls_filter_forbidden', self::json($hiddenFilter, 403)['error_code']);
        self::assertSame(0, $requestTableQueries);

        // Search touches masked requester_name -> 403 BEFORE SQL.
        $maskedSearch = $this->accessRequest('GET', '/api/v1/crm/requests?search=ivan');
        self::assertSame(403, $maskedSearch->getStatusCode());
        self::assertSame('sales.fls_filter_forbidden', self::json($maskedSearch, 403)['error_code']);
        self::assertSame(0, $requestTableQueries);

        // Unfiltered list succeeds with hidden field stripped and masked field masked.
        $ok = self::json($this->accessRequest('GET', '/api/v1/crm/requests'), 200);
        self::assertCount(1, $ok['data']);
        self::assertArrayNotHasKey('intake_channel', $ok['data'][0]);
        self::assertSame('***@example.test', $ok['data'][0]['requester_name']);
    }

    public function test_sales_saved_view_catalog_and_executor_are_registered_for_all_sales_entities(): void
    {
        $catalog = $this->app->make(InMemoryEntityFieldCatalog::class);
        $registry = $this->app->make(SavedViewExecutorRegistry::class);

        $expectedTables = [
            'sales.request' => 'crm.crm_requests',
            'sales.lead' => 'crm.crm_leads',
            'sales.deal' => 'crm.crm_deals',
            'sales.contact' => 'crm.crm_contacts',
            'sales.company' => 'crm.crm_companies',
        ];

        $taggedExecutors = iterator_to_array($this->app->tagged(SavedViewsModuleManifest::EXECUTORS_TAG));
        $salesExecutors = array_values(array_filter(
            $taggedExecutors,
            static fn (mixed $executor): bool => $executor instanceof SalesSavedViewEntityExecutor,
        ));
        self::assertCount(1, $salesExecutors);

        foreach ($expectedTables as $entityKey => $expectedTable) {
            $type = EntityTypeKey::fromString($entityKey);
            self::assertSame($expectedTable, $catalog->tableFor($type));
            self::assertNotEmpty($catalog->fieldsFor($type));
            self::assertTrue($salesExecutors[0]->supports($type));
            $resolved = $registry->resolve($type);
            self::assertInstanceOf(SavedViewEntityExecutor::class, $resolved);
            self::assertTrue($resolved->supports($type));
        }
    }

    /** @param array<int|string, string|array<string, mixed>> $grants */
    private function setGrants(array $grants): void
    {
        $now = $this->admin->raw("pg_catalog.timezone('UTC', pg_catalog.clock_timestamp())");
        $tenant = [
            'panel' => 'crm',
            'tenant_key' => 'account:'.$this->accountId,
            'tenant_type' => 'account',
            'tenant_id' => $this->accountId,
        ];
        $this->admin->table('access.acc_role_permissions')->where('role_id', self::ROLE)->delete();
        $permissionKeys = [];
        foreach ($grants as $key => $value) {
            $permissionKey = is_int($key) ? (string) $value : $key;
            $permissionKeys[] = $permissionKey;
            if (is_int($key)) {
                $this->putGrant(self::ROLE, $permissionKey);
            } else {
                $this->putGrant(self::ROLE, $permissionKey, is_array($value) ? $value : []);
            }
        }
        if ($permissionKeys !== []) {
            $this->admin->table('access.azg_permissions')->insertOrIgnore(array_map(
                static fn (string $permissionKey): array => $tenant + [
                    'name' => $permissionKey,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                array_values(array_unique($permissionKeys)),
            ));
        }
        $this->admin->table('access.acc_role_permissions')->where('role_id', self::ROLE)->update(['account_id' => $this->accountId]);
        $this->admin->table('access.acc_roles')->where('id', self::ROLE)
            ->update(['role_revision' => $this->admin->raw('role_revision + 1')]);
        $revision = (int) $this->admin->table('access.acc_roles')->where('id', self::ROLE)->value('role_revision');
        $this->admin->table('access.acc_active_role_sessions')->where('active_role_id', self::ROLE)
            ->update(['bound_role_revision' => $revision]);
        $this->admin->table('access.azg_panel_state')->where('panel', 'crm')
            ->update(['version' => $this->admin->raw('version + 1'), 'epoch' => $this->admin->raw('epoch + 1'), 'updated_at' => $now]);
    }

    /** @return array{0: string, 1: string} */
    private function seedSalesPipeline(string $type): array
    {
        $pipelineId = (string) $this->admin->table('crm.crm_pipelines')->insertGetId([
            'company_id' => self::COMPANY,
            'entity_type' => $type,
            'code' => $type,
            'name' => ucfirst($type),
            'is_default' => true,
        ]);
        $firstStageId = (string) $this->admin->table('crm.crm_stages')->insertGetId([
            'company_id' => self::COMPANY,
            'pipeline_id' => $pipelineId,
            'code' => 'first',
            'name' => 'First',
            'semantics' => 'open',
            'win_probability' => 10,
            'default_forecast_category' => 'pipeline',
            'sort_order' => 0,
        ]);
        $this->admin->table('crm.crm_stages')->insert([
            'company_id' => self::COMPANY,
            'pipeline_id' => $pipelineId,
            'code' => 'next',
            'name' => 'Next',
            'semantics' => 'open',
            'win_probability' => 30,
            'default_forecast_category' => 'pipeline',
            'sort_order' => 1,
        ]);

        return [$pipelineId, $firstStageId];
    }

    private function insertConversation(string $companyId, ?string $assignedUserId = null): string
    {
        return (string) $this->admin->table('crm.crm_conversations')->insertGetId([
            'company_id' => $companyId,
            'channel_type' => 'messenger',
            'external_thread_key' => 'thread-'.UuidV7::generate(),
            'status' => 'unassigned',
            'assigned_user_id' => $assignedUserId,
        ]);
    }
}
