<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Sales;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use FlexCrm\Tests\CrmCore\Feature\AccessControl\AccessHttpPostgresTestCase;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__).'/AccessControl/RoleAntiEscalationGuardTest.php';

#[Group('pg-integration')]
final class ClientMergeTest extends AccessHttpPostgresTestCase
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
            'key_id' => 'f64-fixture',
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
            ['f64-fixture' => sodium_crypto_sign_publickey($pair)],
            static fn (string $account): string => $account === self::ACCOUNT ? $canonical->canonicalizeValue($payload) : '',
        );
        sodium_memzero($pair);
        $this->app->instance(TariffGatePort::class, $gate);
        $this->app->instance(SignedTariffGate::class, $gate);
        $this->controlPlane(static fn (): array => throw new \LogicException('Unplanned identity Wire lookup.'));
    }

    public function test_contact_merge_preview_and_merge_with_selection_versions_and_link_rebind(): void
    {
        $this->setGrants([
            'crm.contact.view',
            'crm.contact.create',
            'crm.contact.edit',
            'crm.contact.delete',
            'crm.company.view',
            'crm.company.create',
            'crm.company.edit',
            'crm.company.delete',
        ]);

        $company1 = self::json($this->accessRequest('POST', '/api/v1/crm/companies', [
            'name' => 'Alpha Counterparty LLC',
            'entity_kind' => 'rf_org',
        ]), 201)['data'];
        $company2 = self::json($this->accessRequest('POST', '/api/v1/crm/companies', [
            'name' => 'Beta Counterparty LLC',
            'entity_kind' => 'rf_org',
        ]), 201)['data'];

        $survivor = self::json($this->accessRequest('POST', '/api/v1/crm/contacts', [
            'full_name' => 'Ivan Petrov',
            'primary_phone' => '+79991112233',
            'primary_email' => 'old@example.com',
        ]), 201)['data'];
        $victim = self::json($this->accessRequest('POST', '/api/v1/crm/contacts', [
            'full_name' => 'Ivan Petrov Dup',
            'primary_phone' => '+79991112244',
            'primary_email' => 'new@example.com',
        ]), 201)['data'];

        self::json($this->accessRequest('POST', '/api/v1/crm/contacts/'.$survivor['id'].'/companies', [
            'crm_company_id' => $company1['id'],
            'is_primary' => true,
        ]), 201);
        self::json($this->accessRequest('POST', '/api/v1/crm/contacts/'.$victim['id'].'/companies', [
            'crm_company_id' => $company2['id'],
            'is_primary' => true,
        ]), 201);

        $preview = self::json($this->accessRequest('POST', '/api/v1/crm/contacts/merge-preview', [
            'survivor_id' => $survivor['id'],
            'victim_id' => $victim['id'],
        ]), 200)['data'];

        self::assertSame('contact', $preview['entity_type']);
        self::assertSame($survivor['id'], $preview['survivor_id']);
        self::assertSame($victim['id'], $preview['victim_id']);
        self::assertSame(1, $preview['expected_versions'][$survivor['id']]);
        self::assertSame(1, $preview['expected_versions'][$victim['id']]);
        self::assertSame(1, $preview['transferable_links']['contact_company_links']);

        $fieldNames = array_column($preview['fields'], 'field');
        self::assertContains('primary_email', $fieldNames);
        self::assertContains('primary_phone', $fieldNames);

        $mergeBody = [
            'survivor_id' => $survivor['id'],
            'victim_id' => $victim['id'],
            'expected_versions' => $preview['expected_versions'],
            'selection' => [
                'primary_email' => 'victim',
            ],
        ];
        $headers = ['Idempotency-Key' => 'f64-merge-contact-1'];
        $mergeResp = $this->accessRequest('POST', '/api/v1/crm/contacts/merge', $mergeBody, $headers);
        self::assertSame(204, $mergeResp->getStatusCode());

        // Idempotent replay returns 204
        $replayResp = $this->accessRequest('POST', '/api/v1/crm/contacts/merge', $mergeBody, $headers);
        self::assertSame(204, $replayResp->getStatusCode());

        // Survivor has victim's primary_email and both company links
        $updated = self::json($this->accessRequest('GET', '/api/v1/crm/contacts/'.$survivor['id']), 200)['data'];
        self::assertSame('new@example.com', $updated['primary_email']);
        self::assertSame('+79991112233', $updated['primary_phone']);

        $links = self::json($this->accessRequest('GET', '/api/v1/crm/contacts/'.$survivor['id'].'/companies'), 200)['data'];
        $linkedCompanyIds = array_column($links, 'crm_company_id');
        self::assertContains($company1['id'], $linkedCompanyIds);
        self::assertContains($company2['id'], $linkedCompanyIds);

        // Reverse merge fails (no cycles)
        $reverseResp = $this->accessRequest('POST', '/api/v1/crm/contacts/merge', [
            'survivor_id' => $victim['id'],
            'victim_id' => $survivor['id'],
        ], ['Idempotency-Key' => 'f64-merge-reverse-1']);
        self::assertSame(404, $reverseResp->getStatusCode());

        // Audit record exists with explicit selection
        $audit = $this->admin->table('sales.merge_audit')
            ->where('survivor_id', $survivor['id'])
            ->where('victim_id', $victim['id'])
            ->first();
        self::assertNotNull($audit);
        $resolution = json_decode((string) $audit->field_resolution_jsonb, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('explicit_selection', $resolution['strategy']);
        self::assertSame('victim', $resolution['selection']['primary_email']);
    }

    public function test_merge_rejects_stale_expected_versions_and_supports_n_minus_1_payload(): void
    {
        $this->setGrants([
            'crm.company.view',
            'crm.company.create',
            'crm.company.edit',
            'crm.company.delete',
        ]);

        $c1 = self::json($this->accessRequest('POST', '/api/v1/crm/companies', [
            'name' => 'Gamma LLC',
            'entity_kind' => 'rf_org',
        ]), 201)['data'];
        $c2 = self::json($this->accessRequest('POST', '/api/v1/crm/companies', [
            'name' => 'Gamma Duplicate LLC',
            'entity_kind' => 'rf_org',
        ]), 201)['data'];

        // Stale expected_versions -> 409 merge_conflict
        $conflictResp = $this->accessRequest('POST', '/api/v1/crm/companies/merge', [
            'survivor_id' => $c1['id'],
            'victim_id' => $c2['id'],
            'expected_versions' => [
                $c1['id'] => 999,
                $c2['id'] => 1,
            ],
        ], ['Idempotency-Key' => 'f64-stale-version-1']);
        self::assertSame(409, $conflictResp->getStatusCode());

        // N-1 payload without expected_versions or selection -> 204
        $legacyResp = $this->accessRequest('POST', '/api/v1/crm/companies/merge', [
            'survivor_id' => $c1['id'],
            'victim_id' => $c2['id'],
        ], ['Idempotency-Key' => 'f64-legacy-merge-1']);
        self::assertSame(204, $legacyResp->getStatusCode());
    }

    public function test_duplicates_and_merge_hide_restricted_fields_and_isolate_companies(): void
    {
        $this->setGrants([
            'crm.contact.view',
            'crm.contact.create',
            'crm.contact.edit',
            'crm.contact.delete',
        ]);

        $c1 = self::json($this->accessRequest('POST', '/api/v1/crm/contacts', [
            'full_name' => 'Secret Phone Contact',
            'primary_phone' => '+79995556677',
            'primary_email' => 'secret@example.com',
        ]), 201)['data'];
        $c2 = self::json($this->accessRequest('POST', '/api/v1/crm/contacts', [
            'full_name' => 'Second Contact',
            'primary_phone' => '+79995556688',
            'primary_email' => 'second@example.com',
        ]), 201)['data'];

        // Hide primary_phone via field policy
        $hiddenPhone = ['field_policy' => ['default_mode' => 'read_write', 'fields' => ['primary_phone' => ['mode' => 'hidden']]]];
        $this->setGrants([
            'crm.contact.view' => $hiddenPhone,
            'crm.contact.create',
            'crm.contact.edit' => $hiddenPhone,
            'crm.contact.delete' => $hiddenPhone,
        ]);

        // Duplicate search by hidden primary_phone must NOT leak matches (rejected fail-closed with 400)
        $dupResp = $this->accessRequest('POST', '/api/v1/crm/contacts/duplicates', [
            'primary_phone' => '+79995556677',
        ]);
        self::assertSame(400, $dupResp->getStatusCode());

        // Merge preview must NOT include hidden primary_phone
        $preview = self::json($this->accessRequest('POST', '/api/v1/crm/contacts/merge-preview', [
            'survivor_id' => $c1['id'],
            'victim_id' => $c2['id'],
        ]), 200)['data'];
        $previewFields = array_column($preview['fields'], 'field');
        self::assertNotContains('primary_phone', $previewFields);
        self::assertContains('primary_email', $previewFields);

        // Attempt to select hidden primary_phone in merge -> 403
        $forbiddenResp = $this->accessRequest('POST', '/api/v1/crm/contacts/merge', [
            'survivor_id' => $c1['id'],
            'victim_id' => $c2['id'],
            'selection' => ['primary_phone' => 'victim'],
        ], ['Idempotency-Key' => 'f64-hidden-field-1']);
        self::assertSame(403, $forbiddenResp->getStatusCode());

        // Cross-company merge-preview with a contact belonging to Company B -> 404 (RLS + company isolation)
        $companyB = '0194f3a0-0002-7000-8000-000000000099';
        $labelB = 'c_'.str_replace('-', '', $companyB);
        $this->admin->table('org.companies')->insert([
            'id' => $companyB,
            'label' => $labelB,
            'path' => $labelB,
            'kind' => 'legal_entity',
            'name' => 'Company B Isolation',
        ]);
        $contactB = (string) $this->admin->table('sales.contacts')->insertGetId([
            'company_id' => $companyB,
            'full_name' => 'Foreign Company Contact',
            'normalized_full_name' => 'foreign company contact',
            'primary_email' => 'foreign@example.com',
        ]);
        $crossCompanyResp = $this->accessRequest('POST', '/api/v1/crm/contacts/merge-preview', [
            'survivor_id' => $c1['id'],
            'victim_id' => $contactB,
        ]);
        self::assertSame(404, $crossCompanyResp->getStatusCode());
    }

    /** @param array<int|string, mixed> $grants */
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
}
