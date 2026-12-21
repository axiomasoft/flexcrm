<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Sales;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use FlexCrm\Modules\Sales\Application\Actions\AttributeCampaignRequestAction;
use FlexCrm\Modules\Sales\Application\Actions\ReadCampaignAttributionAction;
use FlexCrm\Modules\Sales\Application\Actions\RecordCampaignClickReceiptAction;
use FlexCrm\Modules\Sales\Application\Actions\RecordCampaignDeliveryOutcomeAction;
use FlexCrm\Modules\Sales\Infrastructure\Marketing\CampaignDeliveryWorker;
use FlexCrm\Modules\Sales\Infrastructure\Marketing\CampaignReceiptVerifier;
use FlexCrm\Modules\Sales\Infrastructure\Marketing\CampaignTransportSimulator;
use FlexCrm\Tests\CrmCore\Feature\AccessControl\AccessHttpPostgresTestCase;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__).'/AccessControl/RoleAntiEscalationGuardTest.php';

#[Group('pg-integration')]
final class CampaignAttributionTest extends AccessHttpPostgresTestCase
{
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
            'key_id' => 'f77-fixture',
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
            ['f77-fixture' => sodium_crypto_sign_publickey($pair)],
            static fn (string $account): string => $account === self::ACCOUNT ? $canonical->canonicalizeValue($payload) : '',
        );
        sodium_memzero($pair);
        $this->app->instance(TariffGatePort::class, $gate);
        $this->app->instance(SignedTariffGate::class, $gate);
        $this->controlPlane(static fn (): array => throw new \LogicException('Unplanned identity Wire lookup.'));
        $this->app->make(CampaignTransportSimulator::class)->reset();
    }

    public function test_click_receipt_dedup_conflict_and_immutable_attribution_window(): void
    {
        $this->setGrants(['crm.contact.view', 'crm.contact.create', 'crm.contact.edit']);
        $fixture = $this->setupConfirmedCampaignDelivery();

        $clickAction = $this->app->make(RecordCampaignClickReceiptAction::class);
        $attributeAction = $this->app->make(AttributeCampaignRequestAction::class);
        $readAction = $this->app->make(ReadCampaignAttributionAction::class);

        $event1 = UuidV7::generate();
        $event2 = UuidV7::generate();
        $t1 = '2026-12-10T10:00:00+00:00';
        $t2 = '2026-12-12T10:00:00+00:00';

        // 1. Two distinct clicks for Alice -> 2 clicks, 1 unique recipient
        $r1 = $this->inCompanyScope(fn (): array => $clickAction->execute($fixture['aliceAttemptId'], $event1, $t1, 'web'));
        $r2 = $this->inCompanyScope(fn (): array => $clickAction->execute($fixture['aliceAttemptId'], $event2, $t2, 'web'));

        self::assertFalse($r1['replayed']);
        self::assertFalse($r2['replayed']);
        self::assertStringStartsWith('fcr1.', $r1['receipt']);

        // 2. Idempotent replay of event1 for same attempt
        $replay = $this->inCompanyScope(fn (): array => $clickAction->execute($fixture['aliceAttemptId'], $event1, $t1, 'web'));
        self::assertTrue($replay['replayed']);
        self::assertSame($r1['id'], $replay['id']);

        // 3. Conflict: same event1 for Bob's attempt -> 409
        try {
            $this->inCompanyScope(fn (): array => $clickAction->execute($fixture['bobAttemptId'], $event1, $t1, 'web'));
            self::fail('Expected 409 conflict for same eventId on different attempt.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
        }

        // 4. Unknown / unconfirmed attempt -> 404
        try {
            $this->inCompanyScope(fn (): array => $clickAction->execute(UuidV7::generate(), UuidV7::generate(), $t1, 'web'));
            self::fail('Expected 404 for unknown attempt.');
        } catch (DomainProblem $e) {
            self::assertSame(404, $e->httpStatus());
        }

        // 5. Expired proof (request 45 days after token issue) -> 422 expired_campaign_proof
        $reqOld = $this->insertSalesRequest('Old Window Request');
        try {
            $this->inCompanyScope(fn (): array => $attributeAction->execute(
                $reqOld,
                $r2['receipt'],
                'web',
                new DateTimeImmutable('2027-02-01T10:00:00+00:00'),
            ));
            self::fail('Expected 422 for expired campaign proof.');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
        }

        // 5b. Click outside 30-day window (click occurred 45 days before request) -> no attribution
        $oldClick = $this->inCompanyScope(fn (): array => $clickAction->execute($fixture['bobAttemptId'], UuidV7::generate(), '2026-10-01T10:00:00+00:00', 'web'));
        $outOfWindow = $this->inCompanyScope(fn (): array => $attributeAction->execute(
            $reqOld,
            $oldClick['receipt'],
            'web',
            new DateTimeImmutable('2026-12-15T10:00:00+00:00'),
        ));
        self::assertFalse($outOfWindow['attributed']);

        // 6. Within 30-day window -> picks latest confirmed touch (r2) and fixes it immutably
        $reqInWindow = $this->insertSalesRequest('In Window Request');
        $attached = $this->inCompanyScope(fn (): array => $attributeAction->execute(
            $reqInWindow,
            $r1['receipt'],
            'web',
            new DateTimeImmutable('2026-12-15T10:00:00+00:00'),
        ));
        self::assertTrue($attached['attributed']);
        self::assertTrue($attached['changed']);
        self::assertSame($r2['id'], $attached['campaignClickReceiptId']);

        // Repeat does NOT overwrite existing attribution
        $repeat = $this->inCompanyScope(fn (): array => $attributeAction->execute(
            $reqInWindow,
            $r1['receipt'],
            'web',
            new DateTimeImmutable('2026-12-16T10:00:00+00:00'),
        ));
        self::assertTrue($repeat['attributed']);
        self::assertFalse($repeat['changed']);
        self::assertSame($r2['id'], $repeat['campaignClickReceiptId']);

        // Check funnel numbers (2 clicks for Alice + 1 old click for Bob = 3 clicks, 2 unique recipients)
        $report = $this->inCompanyScope(fn (): array => $readAction->execute($fixture['campaignId']));
        self::assertSame(2, $report['attempts']);
        self::assertSame(2, $report['deliveries']);
        self::assertNull($report['opens']);
        self::assertSame('нет данных', $report['opensLabel']);
        self::assertSame(3, $report['clicks']);
        self::assertSame(2, $report['uniqueRecipients']);
        self::assertSame(1, $report['requests']);
    }

    public function test_two_clicks_two_requests_one_won_deal_not_double_counted_and_acl_omits_amounts(): void
    {
        $this->setGrants(['crm.contact.view', 'crm.contact.create', 'crm.contact.edit']);
        $fixture = $this->setupConfirmedCampaignDelivery();

        $clickAction = $this->app->make(RecordCampaignClickReceiptAction::class);
        $attributeAction = $this->app->make(AttributeCampaignRequestAction::class);
        $readAction = $this->app->make(ReadCampaignAttributionAction::class);

        $c1 = $this->inCompanyScope(fn (): array => $clickAction->execute($fixture['aliceAttemptId'], UuidV7::generate(), '2026-12-17T10:00:00+00:00', 'web'));
        $c2 = $this->inCompanyScope(fn (): array => $clickAction->execute($fixture['aliceAttemptId'], UuidV7::generate(), '2026-12-17T11:00:00+00:00', 'web'));

        $req1 = $this->insertSalesRequest('Request 1');
        $req2 = $this->insertSalesRequest('Request 2');

        $this->inCompanyScope(fn (): array => $attributeAction->execute($req1, $c1['receipt'], 'web', new DateTimeImmutable('2026-12-17T12:00:00+00:00')));
        $this->inCompanyScope(fn (): array => $attributeAction->execute($req2, $c2['receipt'], 'web', new DateTimeImmutable('2026-12-17T12:05:00+00:00')));

        // Lead from req2, Deal has direct source_request_id = req1 AND source_lead_id -> req2 (divergence!)
        $leadId = $this->insertSalesLead('Lead from Req 2', $req2);
        $this->insertWonDeal('Won Deal 1', 'RUB', 150000, $req1, $leadId);

        // Full ACL (canViewAmounts = true)
        $report = $this->inCompanyScope(fn (): array => $readAction->execute(
            campaignId: $fixture['campaignId'],
            canViewAmounts: true,
        ));

        self::assertSame(2, $report['clicks']);
        self::assertSame(1, $report['uniqueRecipients']);
        self::assertSame(2, $report['requests']);
        self::assertSame(1, $report['deals']);
        self::assertSame(['RUB' => 150000], $report['revenueByCurrency']);
        self::assertNotEmpty($report['diagnostics']);
        self::assertSame('deal_source_divergence', $report['diagnostics'][0]['code']);
        self::assertSame($req1, $report['diagnostics'][0]['selectedSourceRequestId']);

        // Restricted ACL (canViewAmounts = false) -> amounts must NOT be disclosed
        $restricted = $this->inCompanyScope(fn (): array => $readAction->execute(
            campaignId: $fixture['campaignId'],
            canViewAmounts: false,
        ));
        self::assertArrayNotHasKey('revenueByCurrency', $restricted);
        self::assertSame(1, $restricted['deals']);
        foreach ($restricted['items'] as $item) {
            self::assertArrayNotHasKey('amountByCurrency', $item);
        }

        // Revoke Alice's consent -> new click receipt must be rejected (409)
        self::json($this->accessRequest('POST', '/api/v1/crm/marketing/consents', [
            'recipientId' => $fixture['aliceId'],
            'listId' => $fixture['listId'],
            'channel' => 'email',
            'purpose' => $fixture['purpose'],
            'action' => 'revoke',
            'policyVersion' => 'v1.0',
            'evidenceRef' => UuidV7::generate(),
        ]), 201);

        try {
            $this->inCompanyScope(fn (): array => $clickAction->execute($fixture['aliceAttemptId'], UuidV7::generate(), '2026-12-17T13:00:00+00:00', 'web'));
            self::fail('Expected 409 when consent is revoked.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
        }
    }

    public function test_http_attribution_endpoint_and_forged_proof_rejected(): void
    {
        $this->setGrants(['crm.contact.view', 'crm.contact.create', 'crm.contact.edit']);
        $fixture = $this->setupConfirmedCampaignDelivery();

        // HTTP GET /api/v1/crm/marketing/campaigns/{id}/attribution
        $res = self::json($this->accessRequest('GET', '/api/v1/crm/marketing/campaigns/'.$fixture['campaignId'].'/attribution'), 200);
        self::assertSame(2, $res['data']['attempts']);
        self::assertSame(2, $res['data']['deliveries']);
        self::assertSame('нет данных', $res['data']['opensLabel']);

        // Unknown campaign -> 404
        self::assertSame(404, $this->accessRequest('GET', '/api/v1/crm/marketing/campaigns/'.UuidV7::generate().'/attribution')->getStatusCode());

        // Forged proof rejected (422) and cross-tenant proof rejected (404)
        $verifier = new CampaignReceiptVerifier();
        try {
            $verifier->verify('fcr1.tampered.sig', self::COMPANY, 'web');
            self::fail('Expected 422 for tampered proof.');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
        }

        $otherTenantToken = $verifier->issue([
            'companyId' => UuidV7::generate(),
            'campaignId' => $fixture['campaignId'],
            'runId' => UuidV7::generate(),
            'campaignRecipientId' => UuidV7::generate(),
            'recipientId' => $fixture['aliceId'],
            'clickReceiptId' => UuidV7::generate(),
            'simulatorEventId' => UuidV7::generate(),
            'occurredAt' => '2026-12-17T10:00:00+00:00',
            'intakeChannel' => 'web',
        ]);
        try {
            $verifier->verify($otherTenantToken, self::COMPANY, 'web');
            self::fail('Expected 404 for cross-tenant proof.');
        } catch (DomainProblem $e) {
            self::assertSame(404, $e->httpStatus());
        }
    }

    /**
     * @return array{campaignId: string, listId: string, purpose: string, aliceId: string, bobId: string, aliceAttemptId: string, bobAttemptId: string}
     */
    private function setupConfirmedCampaignDelivery(): array
    {
        $alice = $this->createContact('Alice F77', 'alice-f77@example.com');
        $bob = $this->createContact('Bob F77', 'bob-f77@example.com');
        $listId = UuidV7::generate();
        $purpose = 'marketing_promo';
        $templateRevId = UuidV7::generate();

        foreach ([$alice, $bob] as $recipientId) {
            self::json($this->accessRequest('POST', '/api/v1/crm/marketing/consents', [
                'recipientId' => $recipientId,
                'listId' => $listId,
                'channel' => 'email',
                'purpose' => $purpose,
                'action' => 'grant',
                'policyVersion' => 'v1.0',
                'evidenceRef' => UuidV7::generate(),
                'destinationAddress' => $recipientId === $alice ? 'alice-f77@example.com' : 'bob-f77@example.com',
            ]), 201);
        }

        $segment = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/segments', [
            'name' => 'F7.7 Attribution Segment',
            'mode' => 'static',
            'staticContactIds' => [$alice, $bob],
        ]), 201)['data'];

        $eval = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/segments/'.$segment['id'].'/evaluate', [
            'version' => 1,
            'channel' => 'email',
            'purpose' => $purpose,
            'listId' => $listId,
        ]), 200)['data'];

        $campaign = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/campaigns', [
            'name' => 'F7.7 Attribution Campaign',
            'segmentId' => $segment['id'],
            'segmentVersion' => 1,
            'listId' => $listId,
            'purpose' => $purpose,
            'channel' => 'email',
            'templateRevisionId' => $templateRevId,
        ]), 201)['data'];

        $started = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/campaigns/'.$campaign['id'].'/commands', [
            'action' => 'start',
            'expectedVersion' => 1,
            'previewDigest' => $eval['previewDigest'],
        ]), 202)['data'];

        $worker = $this->app->make(CampaignDeliveryWorker::class);
        $runId = (string) $started['run']['id'];
        $recipientsById = [];
        foreach ($started['recipients'] as $r) {
            $recipientsById[(string) $r['id']] = (string) $r['recipientId'];
        }
        $this->inCompanyScope(function () use ($worker, $started, $campaign, $runId, $templateRevId, $recipientsById): void {
            foreach ($started['scheduledIntents'] as $intent) {
                $worker->processAttempt([
                    'campaign_id' => $campaign['id'],
                    'run_id' => $runId,
                    'campaign_recipient_id' => $intent['campaignRecipientId'],
                    'recipient_id' => $recipientsById[$intent['campaignRecipientId']],
                    'attempt_id' => $intent['attemptId'],
                    'channel' => 'email',
                    'template_revision_id' => $templateRevId,
                ]);
            }
        });

        $deliveries = self::json($this->accessRequest('GET', '/api/v1/crm/marketing/campaigns/'.$campaign['id'].'/deliveries'), 200)['data']['items'];
        $outcomeAction = $this->app->make(RecordCampaignDeliveryOutcomeAction::class);

        $aliceAttemptId = '';
        $bobAttemptId = '';
        foreach ($deliveries as $item) {
            $attemptId = (string) $item['attemptId'];
            if ((string) $item['recipientId'] === $alice) {
                $aliceAttemptId = $attemptId;
            } else {
                $bobAttemptId = $attemptId;
            }
            $this->inCompanyScope(fn (): array => $outcomeAction->execute(
                attemptId: $attemptId,
                eventId: UuidV7::generate(),
                outcome: 'delivered',
                occurredAt: '2026-12-10T09:00:00+00:00',
            ));
        }

        return [
            'campaignId' => (string) $campaign['id'],
            'listId' => $listId,
            'purpose' => $purpose,
            'aliceId' => $alice,
            'bobId' => $bob,
            'aliceAttemptId' => $aliceAttemptId,
            'bobAttemptId' => $bobAttemptId,
        ];
    }

    /** @return array{pipeline_id: string, stage_id: string} */
    private function ensurePipelineStage(string $entityType): array
    {
        $port = $this->app->make(ScopedDatabasePort::class);
        $db = $port->connection();
        $companyId = $port->scope()->scopeId;

        $stage = $db->selectOne(
            'SELECT p.id AS pipeline_id, s.id AS stage_id
             FROM sales.pipelines p
             JOIN sales.stages s ON s.company_id = p.company_id AND s.pipeline_id = p.id
             WHERE p.company_id = ? AND p.entity_type = ?
             ORDER BY s.sort_order ASC
             LIMIT 1',
            [$companyId, $entityType],
        );
        if ($stage !== null) {
            return ['pipeline_id' => (string) $stage->pipeline_id, 'stage_id' => (string) $stage->stage_id];
        }

        $pipelineId = UuidV7::generate();
        $stageId = UuidV7::generate();
        $db->insert(
            'INSERT INTO sales.pipelines (company_id, id, entity_type, code, name, is_default)
             VALUES (?, ?, ?, ?, ?, true)',
            [$companyId, $pipelineId, $entityType, $entityType.'_default', ucfirst($entityType).' Pipeline'],
        );
        $semantics = $entityType === 'deal' ? 'won' : 'open';
        $winProb = $entityType === 'deal' ? 100 : 0;
        $forecast = $entityType === 'deal' ? 'closed_won' : 'pipeline';
        $db->insert(
            "INSERT INTO sales.stages (company_id, id, pipeline_id, code, name, sort_order, semantics, win_probability, default_forecast_category)
             VALUES (?, ?, ?, 'new', 'New', 1, ?, ?, ?)",
            [$companyId, $stageId, $pipelineId, $semantics, $winProb, $forecast],
        );

        return ['pipeline_id' => $pipelineId, 'stage_id' => $stageId];
    }

    private function insertSalesRequest(string $subject): string
    {
        return $this->inCompanyScope(function () use ($subject): string {
            $port = $this->app->make(ScopedDatabasePort::class);

            return $port->run(function () use ($port, $subject): string {
                $db = $port->connection();
                $companyId = $port->scope()->scopeId;
                $actorId = $port->scope()->actorId ?? UuidV7::generate();
                $stage = $this->ensurePipelineStage('request');
                $id = UuidV7::generate();
                $db->insert(
                    "INSERT INTO sales.requests (company_id, id, pipeline_id, stage_id, subject, intake_channel, owner_id)
                     VALUES (?, ?, ?, ?, ?, 'web', ?)",
                    [$companyId, $id, $stage['pipeline_id'], $stage['stage_id'], $subject, $actorId],
                );

                return $id;
            });
        });
    }

    private function insertSalesLead(string $title, string $sourceRequestId): string
    {
        return $this->inCompanyScope(function () use ($title, $sourceRequestId): string {
            $port = $this->app->make(ScopedDatabasePort::class);

            return $port->run(function () use ($port, $title, $sourceRequestId): string {
                $db = $port->connection();
                $companyId = $port->scope()->scopeId;
                $actorId = $port->scope()->actorId ?? UuidV7::generate();
                $stage = $this->ensurePipelineStage('lead');
                $id = UuidV7::generate();
                $db->insert(
                    'INSERT INTO sales.leads (company_id, id, pipeline_id, stage_id, title, source_request_id, owner_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$companyId, $id, $stage['pipeline_id'], $stage['stage_id'], $title, $sourceRequestId, $actorId],
                );

                return $id;
            });
        });
    }

    private function insertWonDeal(
        string $title,
        string $currency,
        int $amountMinor,
        ?string $sourceRequestId,
        ?string $sourceLeadId,
    ): string {
        return $this->inCompanyScope(function () use ($title, $currency, $amountMinor, $sourceRequestId, $sourceLeadId): string {
            $port = $this->app->make(ScopedDatabasePort::class);

            return $port->run(function () use ($port, $title, $currency, $amountMinor, $sourceRequestId, $sourceLeadId): string {
                $db = $port->connection();
                $companyId = $port->scope()->scopeId;
                $actorId = $port->scope()->actorId ?? UuidV7::generate();
                $stage = $this->ensurePipelineStage('deal');
                $id = UuidV7::generate();
                $db->selectOne("SELECT pg_catalog.set_config('flexcrm.fsm_guard_token', 'test-fixture', true)");
                $db->insert(
                    "INSERT INTO sales.deals (company_id, id, pipeline_id, stage_id, title, status, closed_at, fx_snapshot_locked, currency, amount_minor, source_request_id, source_lead_id, owner_id)
                     VALUES (?, ?, ?, ?, ?, 'won', pg_catalog.clock_timestamp(), true, ?, ?, ?, ?, ?)",
                    [$companyId, $id, $stage['pipeline_id'], $stage['stage_id'], $title, $currency, $amountMinor, $sourceRequestId, $sourceLeadId, $actorId],
                );

                return $id;
            });
        });
    }

    /** @param list<string> $grants */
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
        foreach ($grants as $permissionKey) {
            $this->putGrant(self::ROLE, $permissionKey);
        }
        if ($grants !== []) {
            $this->admin->table('access.azg_permissions')->insertOrIgnore(array_map(
                static fn (string $permissionKey): array => $tenant + [
                    'name' => $permissionKey,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                array_values(array_unique($grants)),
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

    private function createContact(string $fullName, string $email): string
    {
        $res = self::json($this->accessRequest('POST', '/api/v1/crm/contacts', [
            'full_name' => $fullName,
            'primary_email' => $email,
        ]), 201);

        return (string) $res['data']['id'];
    }

    /** @template T @param Closure(): T $callback @return T */
    private function inCompanyScope(Closure $callback): mixed
    {
        return $this->tenant($callback);
    }
}
