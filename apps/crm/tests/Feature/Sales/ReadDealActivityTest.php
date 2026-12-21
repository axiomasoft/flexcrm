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
final class ReadDealActivityTest extends AccessHttpPostgresTestCase
{
    private string $dealPipelineId;
    private string $stageNewId;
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
            'key_id' => 'f63-fixture',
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
            ['f63-fixture' => sodium_crypto_sign_publickey($pair)],
            static fn (string $account): string => $account === self::ACCOUNT ? $canonical->canonicalizeValue($payload) : '',
        );
        sodium_memzero($pair);
        $this->app->instance(TariffGatePort::class, $gate);
        $this->app->instance(SignedTariffGate::class, $gate);
        $this->controlPlane(static fn (): array => throw new \LogicException('Unplanned identity Wire lookup.'));

        [$this->dealPipelineId, $this->stageNewId] = $this->seedSalesPipeline('deal');
        $this->stageWonId = $this->seedExtraStage($this->dealPipelineId, 'won', 'Won', 'won', 30, 100, 'closed_won');
    }

    public function test_activity_creation_is_idempotent_and_rejects_invalid_interval(): void
    {
        $this->setGrants(['crm.deal.view', 'crm.deal.create', 'crm.deal.edit']);

        $deal = self::json($this->accessRequest('POST', '/api/v1/crm/deals', [
            'title' => 'F6.3 Idempotent Deal',
            'pipeline_id' => $this->dealPipelineId,
            'amount_minor' => '100000',
        ]), 201)['data'];

        // Invalid interval: due_at < scheduled_at -> 422
        $invalid = $this->accessRequest('POST', '/api/v1/crm/activities', [
            'activity_type' => 'call',
            'status' => 'planned',
            'direction' => 'out',
            'subject' => 'Invalid interval call',
            'scheduled_at' => '2026-12-20T12:00:00+04:00',
            'due_at' => '2026-12-20T11:00:00+04:00',
            'targets' => [['entity_type' => 'deal', 'entity_id' => $deal['id'], 'is_primary' => true]],
        ]);
        self::assertSame(422, $invalid->getStatusCode());

        // Double request with same Idempotency-Key does not duplicate activity
        $key = 'f63-act-idemp-'.bin2hex(random_bytes(4));
        $body = [
            'activity_type' => 'call',
            'status' => 'planned',
            'direction' => 'out',
            'subject' => 'Follow-up call',
            'scheduled_at' => '2026-12-20T10:00:00+04:00',
            'due_at' => '2026-12-20T10:30:00+04:00',
            'targets' => [['entity_type' => 'deal', 'entity_id' => $deal['id'], 'is_primary' => true]],
        ];

        $first = self::json($this->accessRequest('POST', '/api/v1/crm/activities', $body, headers: ['Idempotency-Key' => $key]), 201)['data'];
        $second = self::json($this->accessRequest('POST', '/api/v1/crm/activities', $body, headers: ['Idempotency-Key' => $key]), 201)['data'];
        self::assertSame($first['id'], $second['id']);

        $list = self::json($this->accessRequest('GET', '/api/v1/crm/activities?target_type=deal&target_id='.$deal['id']), 200)['data'];
        self::assertCount(1, $list);
        self::assertSame($first['id'], $list[0]['id']);
    }

    public function test_activity_etag_reschedule_preserves_timeline_and_enforces_if_match(): void
    {
        $this->setGrants(['crm.deal.view', 'crm.deal.create', 'crm.deal.edit']);

        $deal = self::json($this->accessRequest('POST', '/api/v1/crm/deals', [
            'title' => 'F6.3 ETag Deal',
            'pipeline_id' => $this->dealPipelineId,
            'amount_minor' => '50000',
        ]), 201)['data'];

        $created = self::json($this->accessRequest('POST', '/api/v1/crm/activities', [
            'activity_type' => 'meeting',
            'status' => 'planned',
            'direction' => 'out',
            'subject' => 'Demo meeting',
            'scheduled_at' => '2026-12-21T10:00:00+04:00',
            'due_at' => '2026-12-21T11:00:00+04:00',
            'targets' => [['entity_type' => 'deal', 'entity_id' => $deal['id'], 'is_primary' => true]],
        ]), 201)['data'];

        $showResp = $this->accessRequest('GET', '/api/v1/crm/activities/'.$created['id']);
        self::assertSame(200, $showResp->getStatusCode());
        $etag = $showResp->headers->get('ETag');
        self::assertIsString($etag);
        self::assertStringStartsWith('"activity-', $etag);

        $timelineBefore = self::json($this->accessRequest('GET', '/api/v1/crm/timeline?entity_type=deal&entity_id='.$deal['id']), 200)['data'];
        $timelineIdsBefore = array_column($timelineBefore, 'id');

        // Stale If-Match -> 412
        $staleResp = $this->accessRequest('PATCH', '/api/v1/crm/activities/'.$created['id'], [
            'starts_at' => '2026-12-22T10:00:00+04:00',
            'ends_at' => '2026-12-22T11:00:00+04:00',
        ], headers: ['If-Match' => '"activity-stale0000000000"']);
        self::assertSame(412, $staleResp->getStatusCode());

        // Invalid interval ends_at < starts_at -> 422
        $badInterval = $this->accessRequest('PATCH', '/api/v1/crm/activities/'.$created['id'], [
            'starts_at' => '2026-12-22T12:00:00+04:00',
            'ends_at' => '2026-12-22T11:00:00+04:00',
        ], headers: ['If-Match' => $etag]);
        self::assertSame(422, $badInterval->getStatusCode());

        // Valid If-Match reschedule -> 200 + new ETag, timeline NOT rewritten retroactively
        $patchedResp = $this->accessRequest('PATCH', '/api/v1/crm/activities/'.$created['id'], [
            'starts_at' => '2026-12-22T14:00:00+04:00',
            'ends_at' => '2026-12-22T15:00:00+04:00',
        ], headers: ['If-Match' => $etag]);
        self::assertSame(200, $patchedResp->getStatusCode());
        $newEtag = $patchedResp->headers->get('ETag');
        self::assertIsString($newEtag);
        self::assertNotSame($etag, $newEtag);

        $timelineAfter = self::json($this->accessRequest('GET', '/api/v1/crm/timeline?entity_type=deal&entity_id='.$deal['id']), 200)['data'];
        self::assertSame($timelineIdsBefore, array_column($timelineAfter, 'id'));

        // Activity list filters by due_from / due_until / status
        $filtered = self::json($this->accessRequest(
            'GET',
            '/api/v1/crm/activities?status=planned&target_type=deal&target_id='.$deal['id']
                .'&due_from='.urlencode('2026-12-22T00:00:00+04:00')
                .'&due_until='.urlencode('2026-12-23T00:00:00+04:00'),
        ), 200)['data'];
        self::assertCount(1, $filtered);
        self::assertSame($created['id'], $filtered[0]['id']);
    }

    public function test_timeline_filters_actionable_and_source_and_cursor_is_stable_under_concurrent_insert(): void
    {
        $this->setGrants(['crm.deal.view', 'crm.deal.create', 'crm.deal.edit']);

        $deal = self::json($this->accessRequest('POST', '/api/v1/crm/deals', [
            'title' => 'F6.3 Timeline Deal',
            'pipeline_id' => $this->dealPipelineId,
            'amount_minor' => '75000',
        ]), 201)['data'];

        // Add a note (non-actionable) and 2 activities (actionable)
        $this->seedTimelineNote($deal['id'], 'Initial discovery note');

        self::json($this->accessRequest('POST', '/api/v1/crm/activities', [
            'activity_type' => 'call',
            'status' => 'planned',
            'direction' => 'out',
            'subject' => 'Actionable Call 1',
            'targets' => [['entity_type' => 'deal', 'entity_id' => $deal['id'], 'is_primary' => true]],
        ]), 201);

        self::json($this->accessRequest('POST', '/api/v1/crm/activities', [
            'activity_type' => 'email',
            'status' => 'planned',
            'direction' => 'out',
            'subject' => 'Actionable Email 2',
            'targets' => [['entity_type' => 'deal', 'entity_id' => $deal['id'], 'is_primary' => true]],
        ]), 201);

        // Filter actionable=true
        $actionablePage = self::json($this->accessRequest(
            'GET',
            '/api/v1/crm/timeline?entity_type=deal&entity_id='.$deal['id'].'&actionable=true&source=crm',
        ), 200);
        self::assertCount(2, $actionablePage['data']);
        foreach ($actionablePage['data'] as $row) {
            self::assertTrue($row['actionable']);
            self::assertArrayNotHasKey('payload', $row);
            self::assertArrayNotHasKey('fileName', $row);
        }

        // Cursor pagination stability under concurrent insert
        $page1 = self::json($this->accessRequest(
            'GET',
            '/api/v1/crm/timeline?entity_type=deal&entity_id='.$deal['id'].'&limit=1',
        ), 200);
        self::assertCount(1, $page1['data']);
        self::assertNotNull($page1['next_cursor']);
        $firstId = $page1['data'][0]['id'];

        // Concurrent insert while paginating
        $this->seedTimelineNote($deal['id'], 'Concurrent note inserted during pagination');

        $page2 = self::json($this->accessRequest(
            'GET',
            '/api/v1/crm/timeline?entity_type=deal&entity_id='.$deal['id'].'&limit=10'
                .'&after_id='.$page1['next_cursor']['id']
                .'&after_at='.urlencode($page1['next_cursor']['occurred_at']),
        ), 200);
        $page2Ids = array_column($page2['data'], 'id');
        self::assertNotContains($firstId, $page2Ids);
        self::assertNotEmpty($page2Ids);
    }

    public function test_close_preview_reports_blockers_enforces_version_and_permissions(): void
    {
        $this->setGrants(['crm.deal.view', 'crm.deal.create', 'crm.deal.edit', 'crm.deal.move_stage']);

        $deal = self::json($this->accessRequest('POST', '/api/v1/crm/deals', [
            'title' => 'F6.3 Close Preview Deal',
            'pipeline_id' => $this->dealPipelineId,
            'amount_minor' => '120000',
        ]), 201)['data'];

        // Create an open activity -> should appear in blockers
        self::json($this->accessRequest('POST', '/api/v1/crm/activities', [
            'activity_type' => 'call',
            'status' => 'planned',
            'direction' => 'out',
            'subject' => 'Pending closing call',
            'targets' => [['entity_type' => 'deal', 'entity_id' => $deal['id'], 'is_primary' => true]],
        ]), 201);

        $version = (int) $this->admin->table('sales.deals')->where('id', $deal['id'])->value('version');

        $preview = self::json($this->accessRequest('POST', '/api/v1/crm/deals/'.$deal['id'].'/close-preview', [
            'targetStageId' => $this->stageWonId,
            'expectedVersion' => $version,
        ]), 200);

        self::assertSame($deal['id'], $preview['dealId']);
        self::assertSame($version, $preview['currentVersion']);
        self::assertFalse($preview['canClose']);
        self::assertNotEmpty($preview['openActivities']);
        self::assertSame('open_activity', $preview['blockers'][0]['kind']);

        // Stale expectedVersion -> 409 version_conflict
        $stale = $this->accessRequest('POST', '/api/v1/crm/deals/'.$deal['id'].'/close-preview', [
            'targetStageId' => $this->stageWonId,
            'expectedVersion' => $version + 10,
        ]);
        self::assertSame(409, $stale->getStatusCode());

        // Missing crm.deal.move_stage -> 403
        $this->setGrants(['crm.deal.view']);
        $denied = $this->accessRequest('POST', '/api/v1/crm/deals/'.$deal['id'].'/close-preview', [
            'targetStageId' => $this->stageWonId,
            'expectedVersion' => $version,
        ]);
        self::assertSame(403, $denied->getStatusCode());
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

    private function seedTimelineNote(string $dealId, string $body): void
    {
        $occurredAt = gmdate('Y-m-d H:i:s.u+00');
        $timelineId = (string) $this->admin->table('sales.timeline')->insertGetId([
            'company_id' => self::COMPANY,
            'occurred_at' => $occurredAt,
            'entry_type' => 'note',
            'visibility_scope' => 'public_to_record',
            'source_module' => 'crm',
            'author_id' => self::ACTOR,
            'is_editable' => $this->admin->raw('true'),
            'title' => 'Note',
            'body' => $body,
        ]);
        $this->admin->table('sales.timeline_targets')->insert([
            'company_id' => self::COMPANY,
            'timeline_id' => $timelineId,
            'occurred_at' => $occurredAt,
            'entity_type' => 'deal',
            'entity_id' => $dealId,
            'visibility_scope' => 'public_to_record',
            'author_id' => self::ACTOR,
            'is_hidden' => $this->admin->raw('false'),
        ]);
    }
}
