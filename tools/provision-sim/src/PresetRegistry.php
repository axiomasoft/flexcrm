<?php

declare(strict_types=1);

namespace FlexCrm\Tools\ProvisionSim;

use FlexCrm\Modules\Access\Domain\SystemRoleCode;
use InvalidArgumentException;

/**
 * Authoritative registry for simulation scenario presets.
 *
 * Defines canonical account provisioning commands, multi-DB topologies,
 * L2/L3 organizational trees, quota overrides (decimal strings or null for unlimited),
 * and profile-aware funding modes aligned with 01-provisioning-and-tenancy-scenarios.
 */
final class PresetRegistry
{
    public const string PROFILE_M1_MVP = 'm1-mvp';
    public const string PROFILE_FULL = 'full';

    /** @var array<string, string> */
    public const array FUNDING_MODE_BY_PROFILE = [
        self::PROFILE_M1_MVP => 'pre_billing_stub',
        self::PROFILE_FULL => 'billium_ar',
    ];

    /** @var list<string> */
    public const array PRESET_NAMES = [
        'solo_basic',
        'smb_pro',
        'holding_construction_ent',
        'cross_account_accountant',
    ];

    /** @var list<string> */
    public const array PRODUCTION_PRESET_NAMES = [
        'base_per_seat',
        'aifina_federated',
        'enterprise_full',
    ];

    /** @return list<string> */
    public static function systemRoles(): array
    {
        if (!enum_exists(SystemRoleCode::class)) {
            require_once dirname(__DIR__, 3).'/modules/crm/Access/src/Domain/SystemRoleCode.php';
        }

        return array_column(SystemRoleCode::cases(), 'value');
    }

    /**
     * Resolve and validate the active FlexCRM profile.
     */
    public function profile(?string $explicit = null): string
    {
        $envProfile = getenv('FLEXCRM_PROFILE');
        $raw = $explicit ?? (is_string($envProfile) && $envProfile !== '' ? $envProfile : ($_ENV['FLEXCRM_PROFILE'] ?? self::PROFILE_M1_MVP));
        $profile = is_string($raw) ? trim($raw) : '';
        if (!array_key_exists($profile, self::FUNDING_MODE_BY_PROFILE)) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported FLEXCRM_PROFILE "%s"; expected one of: %s.',
                $profile,
                implode(', ', array_keys(self::FUNDING_MODE_BY_PROFILE)),
            ));
        }

        return $profile;
    }

    public function fundingMode(?string $profile = null): string
    {
        return self::FUNDING_MODE_BY_PROFILE[$this->profile($profile)];
    }

    /** @return array<string, array<string, mixed>> */
    public function all(?string $profile = null): array
    {
        $resolvedProfile = $this->profile($profile);
        $presets = [];
        foreach (self::PRESET_NAMES as $name) {
            $presets[$name] = $this->get($name, $resolvedProfile);
        }

        return $presets;
    }

    /** @return array<string, array<string, mixed>> */
    public function productionPresets(?string $profile = null): array
    {
        $resolvedProfile = $this->profile($profile);
        $presets = [];
        foreach (self::PRODUCTION_PRESET_NAMES as $name) {
            $presets[$name] = $this->get($name, $resolvedProfile);
        }

        return $presets;
    }

    /** @return array<string, mixed> */
    public function get(string $name, ?string $profile = null): array
    {
        $funding = self::FUNDING_MODE_BY_PROFILE[$this->profile($profile)];
        $definition = match ($name) {
            'solo_basic' => $this->soloBasic($funding),
            'smb_pro' => $this->smbPro($funding),
            'holding_construction_ent' => $this->holdingConstructionEnt($funding),
            'cross_account_accountant' => $this->crossAccountAccountant($funding),
            'base_per_seat' => $this->basePerSeat($funding),
            'aifina_federated' => $this->aifinaFederated($funding),
            'enterprise_full' => $this->enterpriseFull($funding),
            default => throw new InvalidArgumentException(sprintf(
                'Unknown provision-sim preset "%s"; expected one of: %s.',
                $name,
                implode(', ', array_merge(self::PRESET_NAMES, self::PRODUCTION_PRESET_NAMES)),
            )),
        };

        $definition['system_roles'] = self::systemRoles();
        foreach ($definition['accounts'] as &$account) {
            $plan = $account['plan'] ?? $definition;
            $slots = ['plan' => $plan['base_plan_version']];
            foreach ($plan['vertical_slots'] as $slot) {
                $slots[$slot] = str_replace(':', '.', $slot).'_enterprise@1';
            }
            $account['tariff_slots'] = $slots;
            $account['owner_role'] = SystemRoleCode::AccountOwner->value;
        }
        unset($account);
        $this->assertNoFloats($definition, $name);

        return $definition;
    }

    /**
     * Build a ProvisionAccountCommand-compatible payload for one account entry.
     *
     * @param  array<string, mixed>  $preset
     * @param  array<string, mixed>  $accountSpec
     * @return array<string, mixed>
     */
    public function buildCommandPayload(
        array $preset,
        array $accountSpec,
        string $operationId,
        string $signupKey,
        string $slugSuffix,
        bool $isSimResource = true,
    ): array {
        $this->assertNoFloats($preset, 'preset');
        $this->assertNoFloats($accountSpec, 'account');
        $slug = trim(strtolower(substr($accountSpec['slug_prefix'].'-'.$slugSuffix, 0, 63)), '-');

        $owner = $accountSpec['owner'];
        if ($isSimResource && $owner['identity_id'] === null) {
            [$local, $domain] = explode('@', $owner['email'], 2);
            $owner['email'] = $local.'+'.str_replace('-', '', $operationId).'@'.$domain;
        }
        $plan = $accountSpec['plan'] ?? $preset;

        return [
            'operation_id' => $operationId,
            'signup_key' => $signupKey,
            'is_sim_resource' => $isSimResource,
            'owner' => $owner,
            'account' => [
                'slug' => $slug,
                'display_name' => $accountSpec['display_name'],
                'org_mode' => $accountSpec['org_mode'],
                'region_cell_hint' => 'ru-msk-01',
                'default_currency' => 'RUB',
                'initial_companies' => $accountSpec['initial_companies'],
            ],
            'entitlements' => [
                'base_plan_version' => $plan['base_plan_version'],
                'billing_cycle' => $plan['billing_cycle'],
                'funding_mode' => $plan['funding_mode'],
                'vertical_slots' => $plan['vertical_slots'],
                'addon_slots' => $plan['addon_slots'],
                'quota_overrides' => $plan['quota_overrides'],
            ],
            'scenario_preset' => $preset['name'],
        ];
    }

    /** @return array<string, mixed> */
    private function soloBasic(string $funding): array
    {
        return [
            'name' => 'solo_basic',
            'title' => 'Solo / Basic (single company, 1 owner, 1 department, zero vertical slots)',
            'db_count' => 1,
            'org_mode' => 'single',
            'base_plan_version' => 'solo@1',
            'billing_cycle' => 'monthly',
            'funding_mode' => $funding,
            'vertical_slots' => [],
            'addon_slots' => [],
            'quota_overrides' => [
                'org.companies.max' => '1', 'org.seats.max' => '5', 'storage.active_bytes' => '10737418240', 'crm.deals.max' => '1000',
            ],
            'expected_features' => ['org.holding_mode' => false, 'vaulter.collab' => false, 'vaulter.sheets' => false],
            'topology_summary' => ['companies' => 1, 'departments' => 1, 'users' => 1],
            'accounts' => [[
                'account_key' => 'solo',
                'slug_prefix' => 'sim-solo',
                'display_name' => 'Solo Studio IP',
                'org_mode' => 'single',
                'owner' => $this->owner('owner.solo@sim.flexcrm.test', '+79991000001', 'Alexey Petrov'),
                'initial_companies' => [$this->company('solo_ip', null, 'IP Petrov A.S.', 'sole_proprietor', '770100100101', null, '326774600000101', true)],
                'departments' => [$this->dept('general', 'solo_ip', null, 'General Office', 1)],
                'members' => [],
                'vertical_metadata' => [],
            ]],
            'shared_actors' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function smbPro(string $funding): array
    {
        return [
            'name' => 'smb_pro',
            'title' => 'SMB Pro (single company, 5 ltree departments, 6 users, active quotas)',
            'db_count' => 1,
            'org_mode' => 'single',
            'base_plan_version' => 'smb_pro@1',
            'billing_cycle' => 'monthly',
            'funding_mode' => $funding,
            'vertical_slots' => [],
            'addon_slots' => [],
            'quota_overrides' => [
                'org.companies.max' => '3', 'org.seats.max' => '50', 'storage.active_bytes' => '107374182400',
                'crm.deals.max' => '50000', 'ai.credits.monthly' => '2000000',
            ],
            'expected_features' => [
                'tasks.dynamic_workflows.enabled' => true, 'tasks.approvals' => true, 'vaulter.collab' => true,
                'vaulter.sheets' => true, 'vaulter.doc_templates_pdf' => true, 'soc.announcements.requires_ack' => true,
            ],
            'topology_summary' => ['companies' => 1, 'departments' => 5, 'users' => 6],
            'accounts' => [[
                'account_key' => 'smb',
                'slug_prefix' => 'sim-smb',
                'display_name' => 'StroySnab Pro LLC',
                'org_mode' => 'single',
                'owner' => $this->owner('owner.smb@sim.flexcrm.test', '+79992000001', 'Sergey Volkov'),
                'initial_companies' => [$this->company('smb_hq', null, 'StroySnab Pro LLC', 'legal_entity', '7707083893', '770701001', '1027700132195', true)],
                'departments' => [
                    $this->dept('exec', 'smb_hq', null, 'Executive', 1),
                    $this->dept('sales', 'smb_hq', 'exec', 'Commercial Sales', 2),
                    $this->dept('sales_b2b', 'smb_hq', 'exec', 'B2B Desk', 3),
                    $this->dept('accounting', 'smb_hq', 'exec', 'Accounting', 4),
                    $this->dept('operations', 'smb_hq', 'exec', 'Warehouse Ops', 5),
                ],
                'members' => [
                    $this->member('director', 'director.smb@sim.flexcrm.test', 'Olga Sokolova', 'smb_hq', 'exec', 'head', 'company_admin'),
                    $this->member('manager', 'manager.smb@sim.flexcrm.test', 'Dmitry Morozov', 'smb_hq', 'sales', 'head', 'department_head') + ['extra_departments' => ['sales_b2b']],
                    $this->member('accountant', 'accountant.smb@sim.flexcrm.test', 'Natalia Orlova', 'smb_hq', 'accounting', 'head', 'accountant'),
                    $this->member('sales_1', 'sales1.smb@sim.flexcrm.test', 'Igor Kuzmin', 'smb_hq', 'sales_b2b', 'member', 'sales_manager') + ['extra_departments' => ['sales']],
                    $this->member('sales_2', 'sales2.smb@sim.flexcrm.test', 'Anna Lebedeva', 'smb_hq', 'operations', 'member', 'employee'),
                ],
                'vertical_metadata' => [],
            ]],
            'shared_actors' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function holdingConstructionEnt(string $funding): array
    {
        return [
            'name' => 'holding_construction_ent',
            'title' => 'Holding Construction Enterprise (3 companies, 8 departments, 14 users)',
            'db_count' => 1,
            'org_mode' => 'holding',
            'base_plan_version' => 'enterprise@1',
            'billing_cycle' => 'annual',
            'funding_mode' => $funding,
            'vertical_slots' => ['app:construction', 'app:tenant_commerce', 'app:attendance'],
            'addon_slots' => [],
            'quota_overrides' => ['org.companies.max' => '25', 'storage.active_bytes' => '536870912000', 'crm.deals.max' => null],
            'expected_features' => [
                'org.holding_mode' => true, 'vert.construction.enabled' => true, 'commerce.enabled' => true, 'attendance.enabled' => true,
            ],
            'topology_summary' => ['companies' => 3, 'departments' => 8, 'users' => 14],
            'accounts' => [[
                'account_key' => 'holding',
                'slug_prefix' => 'sim-holding',
                'display_name' => 'Monolith Holding Group',
                'org_mode' => 'holding',
                'owner' => $this->owner('owner.holding@sim.flexcrm.test', '+79993000001', 'Viktor Gromov'),
                'initial_companies' => [
                    $this->company('holding_hq', null, 'Monolith Holding Management JSC', 'holding_root', '7702000101', '770201001', '1027702000101', true),
                    $this->company('company_alpha_build', 'holding_hq', 'GC Alpha', 'legal_entity', '7702000202', '770201002', '1027702000202', false),
                    $this->company('company_beta_branch', 'holding_hq', 'Subcontractor Beta', 'legal_entity', '7702000303', '770201003', '1027702000303', false),
                ],
                'departments' => [
                    $this->dept('hq_board', 'holding_hq', null, 'Holding Board', 1),
                    $this->dept('hq_audit', 'holding_hq', 'hq_board', 'Internal Audit', 2),
                    $this->dept('yug_pmo', 'company_alpha_build', null, 'Yug PMO', 1),
                    $this->dept('yug_concrete', 'company_alpha_build', 'yug_pmo', 'Monolithic Frame Works', 2),
                    $this->dept('yug_mep', 'company_alpha_build', 'yug_pmo', 'MEP Installations', 3),
                    $this->dept('yug_procurement', 'company_alpha_build', null, 'Site Procurement', 4),
                    $this->dept('ural_site', 'company_beta_branch', null, 'Ural Site Supervision', 1),
                    $this->dept('ural_qa', 'company_beta_branch', 'ural_site', 'QA & PTO Control', 2),
                ],
                'members' => [
                    $this->member('cfo', 'cfo.holding@sim.flexcrm.test', 'Marina Belova', 'holding_hq', 'hq_audit', 'head', 'company_admin', ['company_alpha_build'])
                        + ['additional_roles' => ['accountant', 'cns_project_director']],
                    $this->member('pmo_lead', 'pmo.holding@sim.flexcrm.test', 'Andrey Tarasov', 'company_alpha_build', 'yug_pmo', 'head', 'cns_project_director'),
                    $this->member('site_eng_1', 'eng1.holding@sim.flexcrm.test', 'Pavel Egorov', 'company_alpha_build', 'yug_concrete', 'head', 'department_head'),
                    $this->member('site_eng_2', 'eng2.holding@sim.flexcrm.test', 'Roman Isaev', 'company_alpha_build', 'yug_mep', 'head', 'department_head'),
                    $this->member('buyer_1', 'buyer1.holding@sim.flexcrm.test', 'Yulia Karpova', 'company_alpha_build', 'yug_procurement', 'head', 'department_head'),
                    $this->member('ural_lead', 'urallead.holding@sim.flexcrm.test', 'Sergey Nikitin', 'company_beta_branch', 'ural_site', 'head', 'company_admin', ['holding_hq']),
                    $this->member('qa_lead', 'qa.holding@sim.flexcrm.test', 'Tatiana Melnik', 'company_beta_branch', 'ural_qa', 'head', 'department_head'),
                    $this->member('sub_mep', 'sub.mep@sim.flexcrm.test', 'Subcontractor MEP Lead', 'company_alpha_build', 'yug_mep', 'member', 'cns_subcontractor_viewer'),
                    $this->member('sub_conc', 'sub.concrete@sim.flexcrm.test', 'Subcontractor Concrete Lead', 'company_alpha_build', 'yug_concrete', 'member', 'cns_subcontractor_viewer'),
                    $this->member('acct_hq', 'acct.hq@sim.flexcrm.test', 'Irina Fedorova', 'holding_hq', 'hq_audit', 'deputy', 'accountant'),
                    $this->member('acct_ural', 'acct.ural@sim.flexcrm.test', 'Ksenia Titova', 'company_beta_branch', 'ural_site', 'member', 'accountant'),
                    $this->member('pto_1', 'pto1.holding@sim.flexcrm.test', 'Oleg Zaytsev', 'company_beta_branch', 'ural_qa', 'member', 'employee'),
                    $this->member('safety_1', 'safety.holding@sim.flexcrm.test', 'Denis Pavlov', 'holding_hq', 'hq_board', 'member', 'cns_safety_officer'),
                ],
                'role_switch_actor' => 'cfo',
                'cloned_roles' => [
                    'cns_project_director' => 'department_head',
                    'cns_safety_officer' => 'employee',
                ],
                'vertical_metadata' => [
                    ['module_key' => 'app:construction', 'kind' => 'subcontractor_registry', 'code' => 'subcontractor_mep_01'],
                    ['module_key' => 'app:construction', 'kind' => 'subcontractor_registry', 'code' => 'subcontractor_concrete_02'],
                ],
            ]],
            'shared_actors' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function crossAccountAccountant(string $funding): array
    {
        $holding = $this->holdingConstructionEnt($funding);
        $smb = $this->smbPro($funding);
        $planKeys = array_flip(['base_plan_version', 'billing_cycle', 'funding_mode',
            'vertical_slots', 'addon_slots', 'quota_overrides', 'expected_features']);
        $alpha = array_replace($holding['accounts'][0], [
            'account_key' => 'acc_alpha', 'slug_prefix' => 'sim-alpha',
            'plan' => array_intersect_key($holding, $planKeys),
        ]);
        $beta = array_replace($smb['accounts'][0], [
            'account_key' => 'acc_beta', 'slug_prefix' => 'sim-beta',
            'plan' => array_intersect_key($smb, $planKeys),
        ]);

        return [
            'name' => 'cross_account_accountant',
            'title' => 'Cross-Account Accountant (2 physical DBs acc_alpha + acc_beta, shared cp_identities.id H1-H4)',
            'db_count' => 2,
            'org_mode' => 'mixed',
            'funding_mode' => $funding,
            'topology_summary' => ['accounts' => 2, 'shared_cp_identities' => 1, 'cp_hotpath_queries' => 0],
            'accounts' => [$alpha, $beta],
            'shared_actors' => [[
                'key' => 'external_accountant',
                'email' => 'accountant.cross@sim.flexcrm.test',
                'phone' => '+79994000099',
                'full_name' => 'Elena Smirnova',
                'memberships' => [
                    'acc_alpha' => ['company_code' => 'company_alpha_build', 'department_code' => 'yug_pmo', 'dept_role' => 'head', 'company_role' => 'accountant_viewer', 'access_role' => 'accountant'],
                    'acc_beta' => ['company_code' => 'smb_hq', 'department_code' => 'accounting', 'dept_role' => 'head',
                        'company_role' => 'account_admin', 'access_role' => 'company_admin', 'delivery_email' => 'accounting.invites@sim.flexcrm.test'],
                ],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    private function basePerSeat(string $funding): array
    {
        return [
            'name' => 'base_per_seat',
            'title' => 'Base Per-Seat Modular Tariff (EntitlementSnapshot v2, 10/10 transferAppSeat, 14d grace -> read_only_excess)',
            'db_count' => 1,
            'org_mode' => 'holding',
            'base_plan_version' => 'base@2',
            'billing_cycle' => 'monthly',
            'funding_mode' => $funding,
            'vertical_slots' => ['app:construction', 'app:construction_external', 'app:hospitality'],
            'addon_slots' => ['addon:ai_pro'],
            'quota_overrides' => [
                'org.companies.max' => '5',
                'org.seats.max' => '10',
                'storage.active_bytes' => '107374182400',
                'crm.deals.max' => '100000',
            ],
            'expected_features' => [
                'crm.core.enabled' => true,
                'construction.ks2_ks3.enabled' => true,
                'hospitality.pms_chessboard.enabled' => true,
                'ai.pro.enabled' => true,
            ],
            'seat_storage' => [
                'tenant_assignments_table' => 'access.acc_app_seat_assignments',
                'tenant_pool_caps_table' => 'access.acc_seat_pool_caps',
                'tenant_outbox_table' => 'access.acc_seat_mutation_outbox',
                'cp_pools_table' => 'entitlements.cp_account_seat_pools',
                'cp_allocations_table' => 'entitlements.cp_seat_allocations',
            ],
            'seat_pools' => [
                'plan:base' => [
                    'purchased_seats' => 10,
                    'licensing_mode' => 'per_seat_subset',
                    'seat_dependency' => 'requires_base_seat',
                    'unit_price_minor' => 149000,
                    'tax_code' => 'vat_exempt_149_2_26',
                ],
                'app:construction' => [
                    'purchased_seats' => 3,
                    'licensing_mode' => 'per_seat_subset',
                    'seat_dependency' => 'requires_base_seat',
                    'unit_price_minor' => 299000,
                    'tax_code' => 'vat_exempt_149_2_26',
                ],
                'app:construction_external' => [
                    'purchased_seats' => 5,
                    'licensing_mode' => 'per_seat_standalone',
                    'seat_dependency' => 'standalone_external_allowed',
                    'unit_price_minor' => 99000,
                    'tax_code' => 'vat_exempt_149_2_26',
                ],
                'app:hospitality' => [
                    'purchased_seats' => 2,
                    'licensing_mode' => 'per_seat_subset',
                    'seat_dependency' => 'requires_base_seat',
                    'unit_price_minor' => 249000,
                    'tax_code' => 'vat_exempt_149_2_26',
                ],
                'addon:ai_pro' => [
                    'purchased_seats' => 10,
                    'licensing_mode' => 'account_flat',
                    'seat_dependency' => 'none',
                    'unit_price_minor' => 490000,
                    'tax_code' => 'vat_exempt_149_2_26',
                ],
            ],
            'entitlement_snapshot_v2' => [
                'schema_version' => 2,
                'signing_alg' => 'Ed25519',
                'canonicalization' => 'RFC8785-JCS',
                'max_bytes' => 16384,
                'ttl_seconds' => 300,
                'stale_until_seconds' => 900,
                'zero_user_lists' => true,
            ],
            'simulation_scenarios' => [
                'fill_and_transfer' => [
                    'slot_key' => 'plan:base',
                    'capacity' => 10,
                    'fill_to' => 10,
                    'operation' => 'transferAppSeat',
                    'oversell_rejected_status' => 402,
                    'oversell_error_code' => 'entitlements.seat_pool_exhausted',
                ],
                'no_owner_bypass' => [
                    'actor_role' => 'company_owner',
                    'missing_slot' => 'app:construction',
                    'expected_status' => 403,
                    'expected_error_code' => 'access.app_seat_required',
                ],
                'downgrade_grace_to_excess_readonly' => [
                    'slot_key' => 'app:construction',
                    'purchased_before' => 3,
                    'purchased_after' => 1,
                    'grace_days' => 14,
                    'initial_state' => 'grace_over_quota',
                    'enforced_state' => 'blocked_over_quota',
                    'excess_seat_status' => 'read_only_excess',
                    'priority_order' => 'is_pinned DESC, seat_ordinal ASC',
                    'excess_count' => 2,
                    'retained_active_count' => 1,
                    'deleted_records_count' => 0,
                    'base_data_preserved' => true,
                ],
            ],
            'topology_summary' => ['companies' => 2, 'departments' => 4, 'users' => 10],
            'accounts' => [[
                'account_key' => 'per_seat',
                'slug_prefix' => 'sim-per-seat',
                'display_name' => 'Modular Per-Seat Holding LLC',
                'org_mode' => 'holding',
                'owner' => $this->owner('owner.perseat@sim.flexcrm.test', '+79995000001', 'Anton Sidorov'),
                'initial_companies' => [
                    $this->company('seat_hq', null, 'Modular Per-Seat HQ', 'holding_root', '7703000101', '770301001', '1027703000101', true),
                    $this->company('seat_branch', 'seat_hq', 'Modular Construction Branch', 'legal_entity', '7703000202', '770301002', '1027703000202', false),
                ],
                'departments' => [
                    $this->dept('hq_exec', 'seat_hq', null, 'HQ Executive', 1),
                    $this->dept('hq_sales', 'seat_hq', 'hq_exec', 'Sales Desk', 2),
                    $this->dept('branch_build', 'seat_branch', null, 'Construction Ops', 1),
                    $this->dept('branch_hotel', 'seat_branch', null, 'Hospitality Ops', 2),
                ],
                'members' => [
                    $this->member('seat_u2', 'u2.perseat@sim.flexcrm.test', 'User Two', 'seat_hq', 'hq_exec', 'head', 'company_admin'),
                    $this->member('seat_u3', 'u3.perseat@sim.flexcrm.test', 'User Three', 'seat_hq', 'hq_sales', 'head', 'sales_manager'),
                    $this->member('seat_u4', 'u4.perseat@sim.flexcrm.test', 'User Four', 'seat_branch', 'branch_build', 'head', 'cns_project_director'),
                    $this->member('seat_u5', 'u5.perseat@sim.flexcrm.test', 'User Five', 'seat_branch', 'branch_build', 'member', 'department_head'),
                    $this->member('seat_u6', 'u6.perseat@sim.flexcrm.test', 'User Six', 'seat_branch', 'branch_build', 'member', 'employee'),
                    $this->member('seat_u7', 'u7.perseat@sim.flexcrm.test', 'User Seven', 'seat_branch', 'branch_hotel', 'head', 'department_head'),
                    $this->member('seat_u8', 'u8.perseat@sim.flexcrm.test', 'User Eight', 'seat_branch', 'branch_hotel', 'member', 'employee'),
                    $this->member('seat_u9', 'u9.perseat@sim.flexcrm.test', 'User Nine', 'seat_hq', 'hq_sales', 'member', 'sales_manager'),
                    $this->member('seat_u10', 'u10.perseat@sim.flexcrm.test', 'User Ten', 'seat_hq', 'hq_sales', 'member', 'accountant'),
                ],
                'vertical_metadata' => [],
            ]],
            'shared_actors' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function aifinaFederated(string $funding): array
    {
        $manifestPath = dirname(__DIR__, 3).'/modules/crm/VerticalHost/manifests/aifina/app-manifest.v2.json';
        $manifest = is_file($manifestPath)
            ? json_decode((string) file_get_contents($manifestPath), true, 64, JSON_THROW_ON_ERROR)
            : [];

        return [
            'name' => 'aifina_federated',
            'title' => 'iFina Federated First-Party Sibling Seam (app:accounting, AiFinaExportPort, MCP aifina_* per-seat gate)',
            'db_count' => 1,
            'org_mode' => 'holding',
            'base_plan_version' => 'enterprise@1',
            'billing_cycle' => 'annual',
            'funding_mode' => $funding,
            'vertical_slots' => ['app:accounting'],
            'addon_slots' => [],
            'quota_overrides' => [
                'org.companies.max' => '10',
                'org.seats.max' => '50',
                'storage.active_bytes' => '214748364800',
            ],
            'expected_features' => [
                'accounting.aifina_federation.enabled' => true,
                'ai.mcp.enabled' => true,
            ],
            'federation' => [
                'slug' => 'aifina',
                'brand' => 'iFina',
                'trust_tier' => 'first_party_sibling',
                'delivery_tier' => 'external_app',
                'slot_key' => 'app:accounting',
                'licensing_mode' => 'hybrid_base_plus_seats',
                'external_db_isolation' => true,
                'direct_db_connections' => 0,
                'contract_interface' => 'FlexCrm\\Sdk\\FederatedModuleContract',
                'placements_contract' => 'AppPlacements',
                'surface_mode' => 'federated_shell_mfe',
                'sso_delegation' => 'SiblingSsoDelegation',
                'n1_export_port' => 'AiFinaExportPort',
                'outbox_reconciliation_tables' => [
                    'integration.aifina_sync_intents',
                    'integration.aifina_export_cursors',
                    'integration.aifina_entity_links',
                    'integration.aifina_reconciliation_runs',
                ],
                'mcp_tools' => [
                    'aifina_get_counterparty_balance',
                    'aifina_list_ledger_entries',
                    'aifina_reconcile_invoice_status',
                    'aifina_create_payment_order_draft',
                    'aifina_list_journal_entries',
                    'aifina_get_invoice_reconciliation',
                    'aifina_list_bank_statements',
                    'aifina_get_tax_calendar',
                    'aifina_create_payment_draft',
                    'aifina_post_primary_document',
                    'aifina_issue_upd_document',
                ],
                'mcp_seat_gate' => [
                    'required_slot' => 'app:accounting',
                    'requires_personal_seat' => true,
                    'legacy_global_ban_removed' => true,
                    'unlicensed_status' => 403,
                    'unlicensed_error_code' => 'access.app_seat_required',
                ],
            ],
            'app_manifest_v2' => $manifest,
            'topology_summary' => ['companies' => 2, 'departments' => 3, 'users' => 4],
            'accounts' => [[
                'account_key' => 'aifina_host',
                'slug_prefix' => 'sim-aifina',
                'display_name' => 'iFina Sibling Host LLC',
                'org_mode' => 'holding',
                'owner' => $this->owner('owner.aifina@sim.flexcrm.test', '+79996000001', 'Dmitry Voronov'),
                'initial_companies' => [
                    $this->company('aifina_hq', null, 'iFina Host Group JSC', 'holding_root', '7704000101', '770401001', '1027704000101', true),
                    $this->company('aifina_trade', 'aifina_hq', 'iFina Trading LLC', 'legal_entity', '7704000202', '770401002', '1027704000202', false),
                ],
                'departments' => [
                    $this->dept('fin_board', 'aifina_hq', null, 'Finance Board', 1),
                    $this->dept('fin_accounting', 'aifina_hq', 'fin_board', 'Chief Accounting', 2),
                    $this->dept('trade_sales', 'aifina_trade', null, 'Commercial Accounting', 1),
                ],
                'members' => [
                    $this->member('chief_accountant', 'chief.aifina@sim.flexcrm.test', 'Irina Kuznetsova', 'aifina_hq', 'fin_accounting', 'head', 'accountant')
                        + ['assigned_app_slots' => ['plan:base', 'app:accounting']],
                    $this->member('staff_accountant', 'staff.aifina@sim.flexcrm.test', 'Maria Pavlova', 'aifina_trade', 'trade_sales', 'member', 'accountant')
                        + ['assigned_app_slots' => ['plan:base', 'app:accounting']],
                    $this->member('sales_lead', 'sales.aifina@sim.flexcrm.test', 'Oleg Smirnov', 'aifina_trade', 'trade_sales', 'head', 'sales_manager')
                        + ['assigned_app_slots' => ['plan:base']],
                ],
                'vertical_metadata' => [],
            ]],
            'shared_actors' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function enterpriseFull(string $funding): array
    {
        return [
            'name' => 'enterprise_full',
            'title' => 'Enterprise Full (3 companies, ltree departments, custom roles, 4-contour FLS, 33 PG 19 roles, Golden Template)',
            'db_count' => 1,
            'org_mode' => 'holding',
            'base_plan_version' => 'enterprise@1',
            'billing_cycle' => 'annual',
            'funding_mode' => $funding,
            'vertical_slots' => ['app:construction', 'app:hospitality', 'app:tenant_commerce', 'app:attendance'],
            'addon_slots' => ['addon:collab', 'addon:sheets'],
            'quota_overrides' => [
                'org.companies.max' => '25',
                'org.seats.max' => '500',
                'storage.active_bytes' => '1099511627776',
                'crm.deals.max' => null,
            ],
            'expected_features' => [
                'org.holding_mode' => true,
                'vert.construction.enabled' => true,
                'hospitality.pms_chessboard.enabled' => true,
                'commerce.enabled' => true,
                'attendance.enabled' => true,
                'vaulter.collab' => true,
                'vaulter.sheets' => true,
            ],
            'security_posture' => [
                'cluster_roles_count' => 33,
                'guc_prefix' => 'flexcrm.',
                'fls_contours' => ['read', 'write', 'query_anti_oracle', 'export_mcp_rag'],
                'verify_gates' => ['V1', 'V2', 'V3', 'V4', 'V5', 'V6', 'V7', 'V8'],
                'golden_template_digest_check' => true,
            ],
            'topology_summary' => ['companies' => 3, 'departments' => 6, 'users' => 8],
            'accounts' => [[
                'account_key' => 'enterprise',
                'slug_prefix' => 'sim-ent',
                'display_name' => 'Apex Enterprise Holding',
                'org_mode' => 'holding',
                'owner' => $this->owner('owner.ent@sim.flexcrm.test', '+79997000001', 'Konstantin Volkov'),
                'initial_companies' => [
                    $this->company('ent_hq', null, 'Apex Holding JSC', 'holding_root', '7705000101', '770501001', '1027705000101', true),
                    $this->company('ent_east', 'ent_hq', 'Apex East LLC', 'legal_entity', '7705000202', '770501002', '1027705000202', false),
                    $this->company('ent_west', 'ent_hq', 'Apex West LLC', 'legal_entity', '7705000303', '770501003', '1027705000303', false),
                ],
                'departments' => [
                    $this->dept('ent_board', 'ent_hq', null, 'Executive Board', 1),
                    $this->dept('ent_audit', 'ent_hq', 'ent_board', 'Internal Audit', 2),
                    $this->dept('east_ops', 'ent_east', null, 'East Operations', 1),
                    $this->dept('east_site', 'ent_east', 'east_ops', 'East Site Alpha', 2),
                    $this->dept('west_ops', 'ent_west', null, 'West Operations', 1),
                    $this->dept('west_fin', 'ent_west', 'west_ops', 'West Finance', 2),
                ],
                'members' => [
                    $this->member('ent_admin', 'admin.ent@sim.flexcrm.test', 'Svetlana Petrova', 'ent_hq', 'ent_audit', 'head', 'company_admin', ['ent_east', 'ent_west'])
                        + ['additional_roles' => ['accountant', 'cns_project_director']],
                    $this->member('east_dir', 'eastdir.ent@sim.flexcrm.test', 'Artem Belov', 'ent_east', 'east_ops', 'head', 'cns_project_director'),
                    $this->member('east_eng', 'easteng.ent@sim.flexcrm.test', 'Kirill Orlov', 'ent_east', 'east_site', 'head', 'department_head'),
                    $this->member('west_dir', 'westdir.ent@sim.flexcrm.test', 'Nikita Sokolov', 'ent_west', 'west_ops', 'head', 'department_head'),
                    $this->member('west_acct', 'westacct.ent@sim.flexcrm.test', 'Elena Morozova', 'ent_west', 'west_fin', 'head', 'accountant'),
                    $this->member('ent_sales', 'sales.ent@sim.flexcrm.test', 'Maxim Kozlov', 'ent_east', 'east_ops', 'member', 'sales_manager'),
                    $this->member('ent_safety', 'safety.ent@sim.flexcrm.test', 'Roman Titov', 'ent_hq', 'ent_board', 'member', 'cns_safety_officer'),
                ],
                'role_switch_actor' => 'ent_admin',
                'cloned_roles' => [
                    'cns_project_director' => 'department_head',
                    'cns_safety_officer' => 'employee',
                ],
                'vertical_metadata' => [],
            ]],
            'shared_actors' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function owner(string $email, string $phone, string $fullName): array
    {
        return ['identity_id' => null, 'email' => $email, 'phone' => $phone, 'full_name' => $fullName, 'locale' => 'ru-RU', 'timezone' => 'Europe/Moscow'];
    }

    /** @return array<string, mixed> */
    private function company(string $code, ?string $parent, string $name, string $kind, string $inn, ?string $kpp, string $ogrn, bool $primary): array
    {
        return ['code' => $code, 'parent_code' => $parent, 'name' => $name, 'kind' => $kind, 'inn' => $inn, 'kpp' => $kpp, 'ogrn' => $ogrn, 'is_primary' => $primary];
    }

    /** @return array<string, mixed> */
    private function dept(string $code, string $company, ?string $parent, string $name, int $order): array
    {
        return ['code' => $code, 'company_code' => $company, 'parent_code' => $parent, 'name' => $name, 'sort_order' => $order];
    }

    /**
     * @param  list<string>  $extraCompanies
     * @return array<string, mixed>
     */
    private function member(string $key, string $email, string $fullName, string $company, string $dept, string $deptRole, string $companyRole, array $extraCompanies = []): array
    {
        $entry = ['key' => $key, 'email' => $email, 'full_name' => $fullName, 'company_code' => $company, 'department_code' => $dept, 'dept_role' => $deptRole, 'company_role' => $companyRole];
        if ($extraCompanies !== []) {
            $entry['extra_companies'] = $extraCompanies;
        }

        return $entry;
    }

    private function assertNoFloats(mixed $value, string $path): void
    {
        if (is_float($value)) {
            throw new InvalidArgumentException(sprintf('Preset "%s" violates zero-float policy.', $path));
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $this->assertNoFloats($v, $path.'.'.(string) $k);
            }
        }
    }
}
