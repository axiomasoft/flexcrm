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
final class EvaluateSegmentTest extends AccessHttpPostgresTestCase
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
            'key_id' => 'f74-fixture',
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
            ['f74-fixture' => sodium_crypto_sign_publickey($pair)],
            static fn (string $account): string => $account === self::ACCOUNT ? $canonical->canonicalizeValue($payload) : '',
        );
        sodium_memzero($pair);
        $this->app->instance(TariffGatePort::class, $gate);
        $this->app->instance(SignedTariffGate::class, $gate);
        $this->controlPlane(static fn (): array => throw new \LogicException('Unplanned identity Wire lookup.'));
    }

    public function test_five_candidates_evaluation_deduplicates_enforces_suppression_and_consent_basis(): void
    {
        $this->setGrants(['crm.contact.view', 'crm.contact.create', 'crm.contact.edit']);

        $c1 = $this->createContact('Alice Primary', 'alice@example.com');
        $c2 = $this->createContact('Alice Duplicate', 'ALICE@example.com');
        $c3 = $this->createContact('Bob Eligible', 'bob@example.com');
        $c4 = $this->createContact('Carol Suppressed', 'carol@example.com');
        $c5 = $this->createContact('Dave NoConsent', 'dave@example.com');

        $listId = UuidV7::generate();
        $purpose = 'marketing_newsletter';

        // Grant verified consent for c1, c2, c3, c4
        foreach ([$c1, $c2, $c3, $c4] as $recipientId) {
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

        // Revoke + suppress c4 with complaint (manual_only)
        self::json($this->accessRequest('POST', '/api/v1/crm/marketing/consents', [
            'recipientId' => $c4,
            'listId' => $listId,
            'channel' => 'email',
            'purpose' => $purpose,
            'action' => 'revoke',
            'policyVersion' => 'v1.0',
            'evidenceRef' => UuidV7::generate(),
            'suppressionReason' => 'complaint',
        ]), 201);

        // Create static segment with all 5 candidates
        $segment = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/segments', [
            'name' => 'F7.4 Five Candidates',
            'mode' => 'static',
            'staticContactIds' => [$c1, $c2, $c3, $c4, $c5],
        ]), 201)['data'];

        self::assertSame(1, $segment['version']);
        self::assertSame(5, $segment['memberCount']);

        // Evaluate segment
        $eval = self::json($this->accessRequest('POST', "/api/v1/crm/marketing/segments/{$segment['id']}/evaluate", [
            'version' => 1,
            'channel' => 'email',
            'purpose' => $purpose,
            'listId' => $listId,
        ]), 200)['data'];

        self::assertSame(5, $eval['summary']['totalCandidates']);
        self::assertSame(2, $eval['summary']['eligibleCount']);
        self::assertSame(1, $eval['summary']['duplicateCount']);
        self::assertSame(2, $eval['summary']['excludedCount']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $eval['previewDigest']);

        $eligibleIds = array_column($eval['eligible'], 'recipientId');
        self::assertSame([$c1, $c3], $eligibleIds);
        self::assertSame($c2, $eval['duplicates'][0]['recipientId']);
        self::assertSame('duplicate_destination', $eval['duplicates'][0]['reason']);

        $excludedByRecipient = [];
        foreach ($eval['excluded'] as $ex) {
            $excludedByRecipient[$ex['recipientId']] = $ex['reason'];
        }
        self::assertSame('suppressed', $excludedByRecipient[$c4]);
        self::assertSame('no_consent_basis', $excludedByRecipient[$c5]);

        // Control example: revoking c1 after preview immediately excludes c1 on re-evaluation
        self::json($this->accessRequest('POST', '/api/v1/crm/marketing/consents', [
            'recipientId' => $c1,
            'listId' => $listId,
            'channel' => 'email',
            'purpose' => $purpose,
            'action' => 'revoke',
            'policyVersion' => 'v1.0',
            'evidenceRef' => UuidV7::generate(),
            'suppressionReason' => 'unsubscribe',
        ]), 201);

        $evalAfterRevoke = self::json($this->accessRequest('POST', "/api/v1/crm/marketing/segments/{$segment['id']}/evaluate", [
            'version' => 1,
            'channel' => 'email',
            'purpose' => $purpose,
            'listId' => $listId,
        ]), 200)['data'];

        self::assertSame(1, $evalAfterRevoke['summary']['eligibleCount']);
        self::assertSame([$c3], array_column($evalAfterRevoke['eligible'], 'recipientId'));
        self::assertNotSame($eval['previewDigest'], $evalAfterRevoke['previewDigest']);
    }

    public function test_hidden_filter_rejected_and_immutable_segment_revisions_preserved(): void
    {
        $this->setGrants(['crm.contact.view', 'crm.contact.create', 'crm.contact.edit']);

        // Hidden / non-allowlisted field must be rejected with 403
        $rejected = $this->accessRequest('POST', '/api/v1/crm/marketing/segments', [
            'name' => 'Hidden Filter Attempt',
            'mode' => 'rules',
            'rule' => [
                'logic' => 'AND',
                'conditions' => [
                    ['field' => 'contact.hidden_secret', 'op' => 'eq', 'value' => 'x'],
                ],
            ],
        ]);
        self::assertSame(403, $rejected->getStatusCode());

        // Valid dynamic rule segment v1
        $v1 = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/segments', [
            'name' => 'Dynamic Email Segment',
            'mode' => 'rules',
            'rule' => [
                'logic' => 'AND',
                'conditions' => [
                    ['field' => 'contact.has_email', 'op' => 'eq', 'value' => true],
                ],
            ],
        ]), 201)['data'];
        self::assertSame(1, $v1['version']);

        // Update to v2
        $v2 = self::json($this->accessRequest('PATCH', "/api/v1/crm/marketing/segments/{$v1['id']}", [
            'expectedVersion' => 1,
            'name' => 'Dynamic Email Segment v2',
            'rule' => [
                'logic' => 'OR',
                'conditions' => [
                    ['field' => 'contact.has_email', 'op' => 'eq', 'value' => true],
                    ['field' => 'contact.has_phone', 'op' => 'eq', 'value' => true],
                ],
            ],
        ]), 200)['data'];
        self::assertSame(2, $v2['version']);

        // Stale expectedVersion -> 409
        $stale = $this->accessRequest('PATCH', "/api/v1/crm/marketing/segments/{$v1['id']}", [
            'expectedVersion' => 1,
            'name' => 'Stale Update',
        ]);
        self::assertSame(409, $stale->getStatusCode());

        // Reading v1 still returns immutable v1
        $readV1 = self::json($this->accessRequest('GET', "/api/v1/crm/marketing/segments/{$v1['id']}?version=1"), 200)['data'];
        self::assertSame('Dynamic Email Segment', $readV1['name']);
        self::assertSame(1, $readV1['version']);

        // List segments returns latest version
        $list = self::json($this->accessRequest('GET', '/api/v1/crm/marketing/segments'), 200)['data'];
        self::assertNotEmpty($list['items']);
    }

    public function test_consent_evidence_does_not_lift_manual_suppression_and_history_hides_pii(): void
    {
        $this->setGrants(['crm.contact.view', 'crm.contact.create', 'crm.contact.edit']);

        $contactId = $this->createContact('Complaint Contact', 'complaint.user@example.com');
        $listId = UuidV7::generate();
        $opId = UuidV7::generate();

        // Grant with explicit operationId
        $grant1 = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/consents', [
            'recipientId' => $contactId,
            'listId' => $listId,
            'channel' => 'email',
            'purpose' => 'promo_offers',
            'action' => 'grant',
            'policyVersion' => 'v2.0',
            'evidenceRef' => UuidV7::generate(),
            'operationId' => $opId,
        ]), 201)['data'];
        self::assertSame(1, $grant1['revision']);

        // Idempotent retry with same operationId returns same record
        $grantRetry = self::json($this->accessRequest('POST', '/api/v1/crm/marketing/consents', [
            'recipientId' => $contactId,
            'listId' => $listId,
            'channel' => 'email',
            'purpose' => 'promo_offers',
            'action' => 'grant',
            'policyVersion' => 'v2.0',
            'evidenceRef' => UuidV7::generate(),
            'operationId' => $opId,
        ]), 201)['data'];
        self::assertSame($grant1['id'], $grantRetry['id']);
        self::assertSame(1, $grantRetry['revision']);

        // Complaint suppression
        self::json($this->accessRequest('POST', '/api/v1/crm/marketing/consents', [
            'recipientId' => $contactId,
            'listId' => $listId,
            'channel' => 'email',
            'purpose' => 'promo_offers',
            'action' => 'revoke',
            'policyVersion' => 'v2.0',
            'evidenceRef' => UuidV7::generate(),
            'suppressionReason' => 'complaint',
        ]), 201);

        // Attempting new grant evidence on manual_only suppression -> 409
        $blockedGrant = $this->accessRequest('POST', '/api/v1/crm/marketing/consents', [
            'recipientId' => $contactId,
            'listId' => $listId,
            'channel' => 'email',
            'purpose' => 'promo_offers',
            'action' => 'grant',
            'policyVersion' => 'v2.1',
            'evidenceRef' => UuidV7::generate(),
        ]);
        self::assertSame(409, $blockedGrant->getStatusCode());

        // History response must not contain raw email
        $historyResp = $this->accessRequest('GET', "/api/v1/crm/marketing/consents?recipientId={$contactId}&listId={$listId}");
        $historyJson = (string) $historyResp->getContent();
        self::assertStringNotContainsString('complaint.user@example.com', $historyJson);
        $history = self::json($historyResp, 200)['data'];
        self::assertCount(2, $history['items']);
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
        $resp = self::json($this->accessRequest('POST', '/api/v1/crm/contacts', [
            'full_name' => $fullName,
            'primary_email' => $email,
        ]), 201);

        return (string) $resp['data']['id'];
    }
}
