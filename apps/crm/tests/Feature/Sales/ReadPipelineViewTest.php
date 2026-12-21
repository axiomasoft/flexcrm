<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Sales;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use FlexCrm\Tests\CrmCore\Feature\AccessControl\AccessHttpPostgresTestCase;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__).'/AccessControl/RoleAntiEscalationGuardTest.php';

#[Group('pg-integration')]
final class ReadPipelineViewTest extends AccessHttpPostgresTestCase
{
    private string $dealPipelineId;
    private string $stageNewId;
    private string $stageProposalId;
    private string $stageWonId;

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
            'key_id' => 'f62-fixture',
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
            ['f62-fixture' => sodium_crypto_sign_publickey($pair)],
            static fn (string $account): string => $account === self::ACCOUNT ? $canonical->canonicalizeValue($payload) : '',
        );
        sodium_memzero($pair);
        $this->app->instance(TariffGatePort::class, $gate);
        $this->app->instance(SignedTariffGate::class, $gate);
        $this->controlPlane(static fn (): array => throw new \LogicException('Unplanned identity Wire lookup.'));

        [$this->dealPipelineId, $this->stageNewId] = $this->seedSalesPipeline('deal');
        $this->stageProposalId = $this->seedExtraStage($this->dealPipelineId, 'proposal', 'Proposal', 'open', 20, 50, 'best_case');
        $this->stageWonId = $this->seedExtraStage($this->dealPipelineId, 'won', 'Won', 'won', 30, 100, 'closed_won');
    }

    public function test_pipeline_view_lists_deals_with_stages_totals_capabilities_and_pagination(): void
    {
        $this->setGrants([
            'crm.deal.view',
            'crm.deal.create',
            'crm.deal.edit',
            'crm.deal.move_stage',
            'crm.pipeline.manage',
        ]);

        $d1 = self::json($this->accessRequest('POST', '/api/v1/crm/deals', [
            'title' => 'Alpha Enterprise',
            'pipeline_id' => $this->dealPipelineId,
            'amount_minor' => '150000',
        ]), 201)['data'];
        $d2 = self::json($this->accessRequest('POST', '/api/v1/crm/deals', [
            'title' => 'Beta Renewal',
            'pipeline_id' => $this->dealPipelineId,
            'amount_minor' => '250000',
        ]), 201)['data'];
        $d3 = self::json($this->accessRequest('POST', '/api/v1/crm/deals', [
            'title' => 'Gamma Expansion',
            'pipeline_id' => $this->dealPipelineId,
            'amount_minor' => '100000',
        ]), 201)['data'];

        $view = self::json($this->accessRequest('GET', '/api/v1/crm/deals?pipeline_id='.$this->dealPipelineId), 200);
        self::assertCount(3, $view['data']);
        self::assertSame(false, $view['meta']['amount_redacted']);
        self::assertTrue($view['meta']['capabilities']['can_manage_pipeline']);
        self::assertTrue($view['meta']['capabilities']['can_move_stage']);
        self::assertTrue($view['meta']['capabilities']['can_create_deal']);

        $stagesById = [];
        foreach ($view['meta']['stages'] as $stage) {
            $stagesById[$stage['id']] = $stage;
        }
        self::assertSame(3, $stagesById[$this->stageNewId]['deal_count']);
        self::assertSame(500000, $stagesById[$this->stageNewId]['total_amount_minor']);
        self::assertSame(0, $stagesById[$this->stageProposalId]['deal_count']);
        self::assertSame(0, $stagesById[$this->stageProposalId]['total_amount_minor']);

        // Keyset pagination
        $page1 = self::json($this->accessRequest('GET', '/api/v1/crm/deals?pipeline_id='.$this->dealPipelineId.'&limit=2'), 200);
        self::assertCount(2, $page1['data']);
        self::assertNotNull($page1['meta']['next_cursor']);

        $page2 = self::json($this->accessRequest('GET', '/api/v1/crm/deals?pipeline_id='.$this->dealPipelineId.'&limit=2&after='.$page1['meta']['next_cursor']), 200);
        self::assertCount(1, $page2['data']);
        self::assertNull($page2['meta']['next_cursor']);
        self::assertSame($d3['id'], $page2['data'][0]['id']);

        // Search filter
        $searched = self::json($this->accessRequest('GET', '/api/v1/crm/deals?search=Beta'), 200);
        self::assertCount(1, $searched['data']);
        self::assertSame($d2['id'], $searched['data'][0]['id']);
    }

    public function test_move_stage_without_pipeline_manage_succeeds_and_pipeline_edit_is_denied(): void
    {
        // Control example (§5): move stage allowed with crm.deal.move_stage, but editing stage denied without crm.pipeline.manage.
        $this->setGrants([
            'crm.deal.view',
            'crm.deal.create',
            'crm.deal.move_stage',
        ]);

        $deal = self::json($this->accessRequest('POST', '/api/v1/crm/deals', [
            'title' => 'Control Deal',
            'pipeline_id' => $this->dealPipelineId,
            'amount_minor' => '320000',
        ]), 201)['data'];

        $moved = self::json($this->accessRequest('POST', '/api/v1/crm/deals/'.$deal['id'].'/stage', [
            'stage_id' => $this->stageProposalId,
            'version' => (int) $deal['version'],
        ]), 200)['data'];

        self::assertSame($this->stageProposalId, $moved['stage_id']);
        self::assertSame((int) $deal['version'] + 1, (int) $moved['version']);

        // Read single deal card: includes stage_history
        $card = self::json($this->accessRequest('GET', '/api/v1/crm/deals/'.$deal['id']), 200)['data'];
        self::assertSame($this->stageProposalId, $card['stage_id']);
        self::assertNotEmpty($card['stage_history']);
        self::assertSame('stage_move', $card['stage_history'][0]['transition_kind']);
        self::assertSame($this->stageProposalId, $card['stage_history'][0]['to_stage_id']);

        // Pipeline view reflects updated stage counts and capabilities
        $view = self::json($this->accessRequest('GET', '/api/v1/crm/deals?pipeline_id='.$this->dealPipelineId), 200);
        self::assertFalse($view['meta']['capabilities']['can_manage_pipeline']);
        self::assertTrue($view['meta']['capabilities']['can_move_stage']);

        $stagesById = [];
        foreach ($view['meta']['stages'] as $stage) {
            $stagesById[$stage['id']] = $stage;
        }
        self::assertSame(0, $stagesById[$this->stageNewId]['deal_count']);
        self::assertSame(1, $stagesById[$this->stageProposalId]['deal_count']);
        self::assertSame(320000, $stagesById[$this->stageProposalId]['total_amount_minor']);

        // Negative check (§5): user without crm.pipeline.manage cannot edit stage
        $denied = $this->accessRequest('PATCH', '/api/v1/crm/stages/'.$this->stageProposalId, [
            'name' => 'Unauthorized Rename',
        ]);
        self::assertSame(403, $denied->getStatusCode());
    }

    public function test_concurrent_move_stage_conflict_returns_409_and_single_history_entry(): void
    {
        $this->setGrants([
            'crm.deal.view',
            'crm.deal.create',
            'crm.deal.move_stage',
        ]);

        $deal = self::json($this->accessRequest('POST', '/api/v1/crm/deals', [
            'title' => 'Concurrent Deal',
            'pipeline_id' => $this->dealPipelineId,
            'amount_minor' => '50000',
        ]), 201)['data'];

        // Manager A moves deal with version 1 -> succeeds
        $first = self::json($this->accessRequest('POST', '/api/v1/crm/deals/'.$deal['id'].'/stage', [
            'stage_id' => $this->stageProposalId,
            'version' => 1,
        ]), 200)['data'];
        self::assertSame(2, (int) $first['version']);

        // Manager B tries to move deal with stale version 1 -> 409 stale_version
        $second = $this->accessRequest('POST', '/api/v1/crm/deals/'.$deal['id'].'/stage', [
            'stage_id' => $this->stageWonId,
            'version' => 1,
        ]);
        self::assertSame(409, $second->getStatusCode());

        // Only 1 stage_move entry in history (plus 1 initial)
        $card = self::json($this->accessRequest('GET', '/api/v1/crm/deals/'.$deal['id']), 200)['data'];
        $moves = array_values(array_filter(
            $card['stage_history'],
            static fn (array $h): bool => $h['transition_kind'] === 'stage_move',
        ));
        self::assertCount(1, $moves);
        self::assertSame($this->stageProposalId, $card['stage_id']);
    }

    public function test_hidden_amount_field_excluded_from_stage_aggregates_and_fls_sort_rejected(): void
    {
        $this->setGrants([
            'crm.deal.view',
            'crm.deal.create',
        ]);

        self::json($this->accessRequest('POST', '/api/v1/crm/deals', [
            'title' => 'Secret Amount Deal',
            'pipeline_id' => $this->dealPipelineId,
            'amount_minor' => '999900',
        ]), 201);

        // Hide amount_minor in field policy for crm.deal.view
        $this->setGrants([
            'crm.deal.view' => [
                'field_policy' => [
                    'default_mode' => 'read_only',
                    'fields' => [
                        'amount_minor' => ['mode' => 'hidden'],
                    ],
                ],
            ],
            'crm.deal.create',
        ]);

        $view = self::json($this->accessRequest('GET', '/api/v1/crm/deals?pipeline_id='.$this->dealPipelineId), 200);
        self::assertCount(1, $view['data']);
        self::assertArrayNotHasKey('amount_minor', $view['data'][0]);
        self::assertTrue($view['meta']['amount_redacted']);
        foreach ($view['meta']['stages'] as $stage) {
            self::assertArrayNotHasKey('total_amount_minor', $stage);
        }

        // Sorting by hidden field is rejected with 403 fls_filter_forbidden before SQL
        $forbidden = $this->accessRequest('GET', '/api/v1/crm/deals?sort=amount_minor&dir=desc');
        self::assertSame(403, $forbidden->getStatusCode());
    }

    public function test_stage_update_with_if_match_enforces_optimistic_concurrency(): void
    {
        $this->setGrants([
            'crm.pipeline.manage',
        ]);

        $showResponse = $this->accessRequest('GET', '/api/v1/crm/stages/'.$this->stageProposalId);
        self::assertSame(200, $showResponse->getStatusCode());
        $etag = $showResponse->headers->get('ETag');
        self::assertIsString($etag);
        self::assertNotSame('', $etag);

        // Update with matching ETag succeeds
        $okResponse = $this->accessRequest(
            'PATCH',
            '/api/v1/crm/stages/'.$this->stageProposalId,
            ['name' => 'Proposal Reviewed'],
            headers: ['If-Match' => $etag],
        );
        self::assertSame(200, $okResponse->getStatusCode());
        $newEtag = $okResponse->headers->get('ETag');
        self::assertIsString($newEtag);
        self::assertNotSame($etag, $newEtag);

        // Update with stale ETag returns 412 Precondition Failed
        $staleResponse = $this->accessRequest(
            'PATCH',
            '/api/v1/crm/stages/'.$this->stageProposalId,
            ['name' => 'Stale Overwrite'],
            headers: ['If-Match' => $etag],
        );
        self::assertSame(412, $staleResponse->getStatusCode());

        // N-1 update without If-Match still succeeds
        $nMinus1 = $this->accessRequest(
            'PATCH',
            '/api/v1/crm/stages/'.$this->stageProposalId,
            ['name' => 'Proposal Final'],
        );
        self::assertSame(200, $nMinus1->getStatusCode());
    }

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

        return [$pipelineId, $firstStageId];
    }

    private function seedExtraStage(
        string $pipelineId,
        string $code,
        string $name,
        string $semantics,
        int $sortOrder,
        int $winProbability,
        string $forecastCategory,
    ): string {
        return (string) $this->admin->table('crm.crm_stages')->insertGetId([
            'company_id' => self::COMPANY,
            'pipeline_id' => $pipelineId,
            'code' => $code,
            'name' => $name,
            'semantics' => $semantics,
            'win_probability' => $winProbability,
            'default_forecast_category' => $forecastCategory,
            'sort_order' => $sortOrder,
        ]);
    }
}
