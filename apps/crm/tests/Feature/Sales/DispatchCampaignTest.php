<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Sales;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use FlexCrm\Modules\Sales\Application\Actions\RecordCampaignDeliveryOutcomeAction;
use FlexCrm\Modules\Sales\Infrastructure\Marketing\CampaignDeliveryWorker;
use FlexCrm\Modules\Sales\Infrastructure\Marketing\CampaignTransportSimulator;
use FlexCrm\Tests\CrmCore\Feature\AccessControl\AccessHttpPostgresTestCase;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__).'/AccessControl/RoleAntiEscalationGuardTest.php';

#[Group('pg-integration')]
final class DispatchCampaignTest extends AccessHttpPostgresTestCase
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
            'key_id' => 'f75-fixture',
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
            ['f75-fixture' => sodium_crypto_sign_publickey($pair)],
            static fn (string $account): string => $account === self::ACCOUNT ? $canonical->canonicalizeValue($payload) : '',
        );
        sodium_memzero($pair);
        $this->app->instance(TariffGatePort::class, $gate);
        $this->app->instance(SignedTariffGate::class, $gate);
        $this->controlPlane(static fn (): array => throw new \LogicException('Unplanned identity Wire lookup.'));
        $this->app->make(CampaignTransportSimulator::class)->reset();
    }

    public function test_campaign_draft_test_send_preview_digest_and_unsubscribe_before_admission(): void
    {
        $this->setGrants(['crm.contact.view', 'crm.contact.create', 'crm.contact.edit']);

        $alice = $this->createContact('Alice Campaign', 'alice-f75@example.com');
        $bob = $this->createContact('Bob Unsub', 'bob-f75@example.com');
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
            ]), 201);
        }

        $segment = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/segments', [
            'name' => 'F7.5 Launch Audience',
            'mode' => 'static',
            'staticContactIds' => [$alice, $bob],
        ]), 201)['data'];

        $eval = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/segments/'.$segment['id'].'/evaluate', [
            'version' => 1,
            'channel' => 'email',
            'purpose' => $purpose,
            'listId' => $listId,
        ]), 200)['data'];
        $previewDigest = (string) $eval['previewDigest'];

        // Create draft campaign
        $campaign = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/campaigns', [
            'name' => 'Spring Promo Draft',
            'segmentId' => $segment['id'],
            'segmentVersion' => 1,
            'listId' => $listId,
            'purpose' => $purpose,
            'channel' => 'email',
        ]), 201)['data'];
        self::assertSame('draft', $campaign['state']);
        self::assertSame(1, $campaign['version']);

        // Update draft with approved template revision -> ready
        $updated = self::json($this->accessRequest('PATCH', '/api/v1/crm/marketing/campaigns/'.$campaign['id'], [
            'expectedVersion' => 1,
            'templateRevisionId' => $templateRevId,
        ]), 200)['data'];
        self::assertSame('ready', $updated['state']);
        self::assertSame(2, $updated['version']);

        // Test send on simulator
        $testResp = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/campaigns/'.$campaign['id'].'/commands', [
            'action' => 'test',
            'expectedVersion' => 2,
            'fixtureId' => 'fixture-alice',
            'variables' => ['first_name' => '<b>Alice</b>'],
        ]), 200)['data'];
        self::assertSame('simulator_test', $testResp['mode']);
        self::assertTrue($testResp['liveTransportBlocked']);
        self::assertStringContainsString('Alice', $testResp['previewBody']);
        self::assertStringNotContainsString('<b>', $testResp['previewBody']);

        // Start with stale previewDigest -> 409
        $staleResp = $this->accessRequest('POST', '/api/v1/crm/marketing/campaigns/'.$campaign['id'].'/commands', [
            'action' => 'start',
            'expectedVersion' => 2,
            'previewDigest' => str_repeat('0', 64),
        ]);
        self::assertSame(409, $staleResp->getStatusCode());

        // Start with valid previewDigest -> 202
        $opId = UuidV7::generate();
        $started = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/campaigns/'.$campaign['id'].'/commands', [
            'action' => 'start',
            'expectedVersion' => 2,
            'previewDigest' => $previewDigest,
            'operationId' => $opId,
        ]), 202)['data'];
        self::assertFalse($started['idempotentReplay']);
        self::assertCount(2, $started['scheduledIntents']);

        // Bob unsubscribes AFTER audience freeze, BEFORE worker admission point!
        self::json($this->accessRequest('POST', '/api/v1/crm/marketing/consents', [
            'recipientId' => $bob,
            'listId' => $listId,
            'channel' => 'email',
            'purpose' => $purpose,
            'action' => 'revoke',
            'policyVersion' => 'v1.0',
            'evidenceRef' => UuidV7::generate(),
            'suppressionReason' => 'unsubscribe',
        ]), 201);

        // Execute worker for both scheduled intents
        $worker = $this->app->make(CampaignDeliveryWorker::class);
        $simulator = $this->app->make(CampaignTransportSimulator::class);
        $runId = (string) $started['run']['id'];

        $recipientsById = [];
        foreach ($started['recipients'] as $r) {
            $recipientsById[(string) $r['id']] = (string) $r['recipientId'];
        }

        $this->asRuntime(function () use ($worker, $started, $campaign, $runId, $templateRevId, $recipientsById): void {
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

        // Verify: Alice was accepted by simulator, Bob was excluded before transport!
        $deliveries = self::json($this->accessRequest('GET', '/api/v1/crm/marketing/campaigns/'.$campaign['id'].'/deliveries'), 200)['data']['items'];
        $statesByRecipient = [];
        foreach ($deliveries as $d) {
            $statesByRecipient[$d['recipientId']] = $d['state'];
        }
        self::assertSame('accepted', $statesByRecipient[$alice]);
        self::assertSame('excluded', $statesByRecipient[$bob]);
        self::assertCount(1, $simulator->dispatched());
    }

    public function test_crash_after_accept_reconciles_without_duplication_and_confirmed_is_terminal(): void
    {
        $this->setGrants(['crm.contact.view', 'crm.contact.create', 'crm.contact.edit']);

        $alice = $this->createContact('Alice Crash', 'alice-crash@example.com');
        $bob = $this->createContact('Bob Fail', 'bob-fail@example.com');
        $carol = $this->createContact('Carol Uncertain', 'carol-uncertain@example.com');
        $listId = UuidV7::generate();
        $purpose = 'marketing_updates';
        $templateRevId = UuidV7::generate();

        foreach ([$alice, $bob, $carol] as $rid) {
            self::json($this->accessRequest('POST', '/api/v1/crm/marketing/consents', [
                'recipientId' => $rid,
                'listId' => $listId,
                'channel' => 'email',
                'purpose' => $purpose,
                'action' => 'grant',
                'policyVersion' => 'v1.0',
                'evidenceRef' => UuidV7::generate(),
            ]), 201);
        }

        $segment = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/segments', [
            'name' => 'F7.5 Reconcile Segment',
            'mode' => 'static',
            'staticContactIds' => [$alice, $bob, $carol],
        ]), 201)['data'];

        $eval = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/segments/'.$segment['id'].'/evaluate', [
            'version' => 1,
            'channel' => 'email',
            'purpose' => $purpose,
            'listId' => $listId,
        ]), 200)['data'];

        $campaign = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/campaigns', [
            'name' => 'Reconcile Campaign',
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

        $simulator = $this->app->make(CampaignTransportSimulator::class);
        $simulator->scriptOutcome($alice, 'crash_after_accept');
        $simulator->scriptOutcome($bob, 'reject');
        $simulator->scriptOutcome($carol, 'uncertain');

        $worker = $this->app->make(CampaignDeliveryWorker::class);
        $runId = (string) $started['run']['id'];
        $recipientsById = [];
        foreach ($started['recipients'] as $r) {
            $recipientsById[(string) $r['id']] = (string) $r['recipientId'];
        }

        $aliceAttemptId = '';
        $bobAttemptId = '';
        $this->asRuntime(function () use (
            $worker, $started, $campaign, $runId, $templateRevId, $recipientsById, $alice, $bob, &$aliceAttemptId, &$bobAttemptId,
        ): void {
            foreach ($started['scheduledIntents'] as $intent) {
                $rid = $recipientsById[$intent['campaignRecipientId']];
                if ($rid === $alice) {
                    $aliceAttemptId = (string) $intent['attemptId'];
                }
                if ($rid === $bob) {
                    $bobAttemptId = (string) $intent['attemptId'];
                }
                $payload = [
                    'campaign_id' => $campaign['id'],
                    'run_id' => $runId,
                    'campaign_recipient_id' => $intent['campaignRecipientId'],
                    'recipient_id' => $rid,
                    'attempt_id' => $intent['attemptId'],
                    'channel' => 'email',
                    'template_revision_id' => $templateRevId,
                ];
                $worker->processAttempt($payload);
                // Re-run reconciliation for Alice after crash_after_accept: must NOT duplicate submission!
                if ($rid === $alice) {
                    $worker->processAttempt($payload);
                }
            }
        });

        // Alice was submitted ONCE even after crash + reconcile
        self::assertSame(1, $simulator->submissionCount($aliceAttemptId));

        // Record verified delivery receipt for Alice -> confirmed
        $receiptAction = $this->app->make(RecordCampaignDeliveryOutcomeAction::class);
        $confirmed = $this->asRuntime(static fn (): array => $receiptAction->execute(
            attemptId: $aliceAttemptId,
            eventId: UuidV7::generate(),
            outcome: 'delivered',
            occurredAt: gmdate('c'),
        ));
        self::assertSame('confirmed', $confirmed['state']);

        // Late conflicting receipt ('failed') MUST NOT overwrite 'confirmed'
        $lateConflict = $this->asRuntime(static fn (): array => $receiptAction->execute(
            attemptId: $aliceAttemptId,
            eventId: UuidV7::generate(),
            outcome: 'failed',
            occurredAt: gmdate('c'),
        ));
        self::assertSame('confirmed', $lateConflict['state']);
        self::assertTrue($lateConflict['preservedConfirmed']);

        // Retry failed: retries ONLY Bob (confirmed failed), leaves Carol (uncertain) untouched!
        $retry = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/campaigns/'.$campaign['id'].'/commands', [
            'action' => 'retry_failed',
            'expectedVersion' => 2,
            'failedAttemptIds' => [$bobAttemptId],
        ]), 202)['data'];
        self::assertSame(1, $retry['retriedCount']);
        self::assertSame(1, $retry['skippedUncertain']);

        // Verify readCampaign summary
        $read = self::json($this->accessRequest('GET', '/api/v1/crm/marketing/campaigns/'.$campaign['id']), 200)['data'];
        self::assertSame(1, $read['summary']['confirmed']);
        self::assertSame(1, $read['summary']['uncertain']);
        self::assertSame(1, $read['summary']['pending']);
    }

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    private function asRuntime(Closure $work): mixed
    {
        return $this->tenant($work);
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
        $response = self::json($this->accessRequest('POST', '/api/v1/crm/contacts', [
            'full_name' => $fullName,
            'primary_email' => $email,
        ]), 201);

        return (string) $response['data']['id'];
    }
}
