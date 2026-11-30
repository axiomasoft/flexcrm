<?php

declare(strict_types=1);

namespace FlexCrm\Tools\ProvisionSim;

use InvalidArgumentException;

/**
 * Authoritative registry for P2.8 simulation scenario presets.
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

    /**
     * Resolve and validate the active FlexCRM profile.
     */
    public function profile(?string $explicit = null): string
    {
        $raw = $explicit ?? (getenv('FLEXCRM_PROFILE') ?: ($_ENV['FLEXCRM_PROFILE'] ?? self::PROFILE_M1_MVP));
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

    /** @return array<string, mixed> */
    public function get(string $name, ?string $profile = null): array
    {
        $funding = self::FUNDING_MODE_BY_PROFILE[$this->profile($profile)];
        $definition = match ($name) {
            'solo_basic' => $this->soloBasic($funding),
            'smb_pro' => $this->smbPro($funding),
            'holding_construction_ent' => $this->holdingConstructionEnt($funding),
            'cross_account_accountant' => $this->crossAccountAccountant($funding),
            default => throw new InvalidArgumentException(sprintf(
                'Unknown provision-sim preset "%s"; expected one of: %s.',
                $name,
                implode(', ', self::PRESET_NAMES),
            )),
        };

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
        $slug = trim(strtolower(substr($accountSpec['slug_prefix'].'-'.$slugSuffix, 0, 63)), '-');

        return [
            'operation_id' => $operationId,
            'signup_key' => $signupKey,
            'is_sim_resource' => $isSimResource,
            'owner' => $accountSpec['owner'],
            'account' => [
                'slug' => $slug,
                'display_name' => $accountSpec['display_name'],
                'org_mode' => $accountSpec['org_mode'],
                'region_cell_hint' => 'ru-msk-01',
                'default_currency' => 'RUB',
                'initial_companies' => $accountSpec['initial_companies'],
            ],
            'entitlements' => [
                'base_plan_version' => $preset['base_plan_version'],
                'billing_cycle' => $preset['billing_cycle'],
                'funding_mode' => $preset['funding_mode'],
                'vertical_slots' => $preset['vertical_slots'],
                'addon_slots' => $preset['addon_slots'],
                'quota_overrides' => $preset['quota_overrides'],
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
            'base_plan_version' => 'solo@2026-01',
            'billing_cycle' => 'monthly',
            'funding_mode' => $funding,
            'vertical_slots' => [],
            'addon_slots' => [],
            'quota_overrides' => ['crm.companies.max' => '1', 'org.departments.max' => '1', 'org.seats.max' => '1', 'storage.active_bytes' => '5368709120'],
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
            'base_plan_version' => 'smb_pro@2026-01',
            'billing_cycle' => 'monthly',
            'funding_mode' => $funding,
            'vertical_slots' => ['app:attendance', 'app:tenant_commerce'],
            'addon_slots' => ['addon:storage'],
            'quota_overrides' => ['crm.companies.max' => '1', 'org.departments.max' => '25', 'org.seats.max' => '25', 'storage.active_bytes' => '107374182400'],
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
                    $this->dept('sales_b2b', 'smb_hq', 'sales', 'B2B Desk', 3),
                    $this->dept('accounting', 'smb_hq', 'exec', 'Accounting', 4),
                    $this->dept('operations', 'smb_hq', 'exec', 'Warehouse Ops', 5),
                ],
                'members' => [
                    $this->member('director', 'director.smb@sim.flexcrm.test', 'Olga Sokolova', 'smb_hq', 'exec', 'head', 'director'),
                    $this->member('manager', 'manager.smb@sim.flexcrm.test', 'Dmitry Morozov', 'smb_hq', 'sales', 'head', 'manager'),
                    $this->member('accountant', 'accountant.smb@sim.flexcrm.test', 'Natalia Orlova', 'smb_hq', 'accounting', 'head', 'accountant'),
                    $this->member('sales_1', 'sales1.smb@sim.flexcrm.test', 'Igor Kuzmin', 'smb_hq', 'sales_b2b', 'member', 'sales'),
                    $this->member('sales_2', 'sales2.smb@sim.flexcrm.test', 'Anna Lebedeva', 'smb_hq', 'operations', 'member', 'sales'),
                ],
                'vertical_metadata' => [
                    ['module_key' => 'app:attendance', 'kind' => 'shift_schedule', 'code' => 'default_5x2'],
                    ['module_key' => 'app:tenant_commerce', 'kind' => 'price_book', 'code' => 'smb_standard'],
                ],
            ]],
            'shared_actors' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function holdingConstructionEnt(string $funding): array
    {
        return [
            'name' => 'holding_construction_ent',
            'title' => 'Holding Construction Enterprise (3 companies, 8 departments, 14 users, unlimited holding_mode)',
            'db_count' => 1,
            'org_mode' => 'holding',
            'base_plan_version' => 'holding_enterprise@2026-01',
            'billing_cycle' => 'annual',
            'funding_mode' => $funding,
            'vertical_slots' => ['app:construction', 'app:tenant_commerce', 'app:attendance'],
            'addon_slots' => ['addon:storage', 'addon:holding_audit'],
            'quota_overrides' => ['crm.companies.max' => null, 'org.departments.max' => null, 'org.holding_mode' => null, 'org.seats.max' => '250', 'storage.active_bytes' => null],
            'topology_summary' => ['companies' => 3, 'departments' => 8, 'users' => 14],
            'accounts' => [[
                'account_key' => 'holding',
                'slug_prefix' => 'sim-holding',
                'display_name' => 'Monolith Holding Group',
                'org_mode' => 'holding',
                'owner' => $this->owner('owner.holding@sim.flexcrm.test', '+79993000001', 'Viktor Gromov'),
                'initial_companies' => [
                    $this->company('holding_hq', null, 'Monolith Holding Management JSC', 'holding_root', '7702000101', '770201001', '1027702000101', true),
                    $this->company('company_alpha_build', 'holding_hq', 'Monolith Yug Build LLC', 'legal_entity', '7702000202', '770201002', '1027702000202', false),
                    $this->company('company_beta_branch', 'company_alpha_build', 'Monolith Ural Branch', 'branch', '7702000303', '770201003', '1027702000303', false),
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
                    $this->member('cfo', 'cfo.holding@sim.flexcrm.test', 'Marina Belova', 'holding_hq', 'hq_audit', 'head', 'director', ['company_alpha_build']),
                    $this->member('pmo_lead', 'pmo.holding@sim.flexcrm.test', 'Andrey Tarasov', 'company_alpha_build', 'yug_pmo', 'head', 'pmo_lead'),
                    $this->member('site_eng_1', 'eng1.holding@sim.flexcrm.test', 'Pavel Egorov', 'company_alpha_build', 'yug_concrete', 'head', 'foreman'),
                    $this->member('site_eng_2', 'eng2.holding@sim.flexcrm.test', 'Roman Isaev', 'company_alpha_build', 'yug_mep', 'head', 'foreman'),
                    $this->member('buyer_1', 'buyer1.holding@sim.flexcrm.test', 'Yulia Karpova', 'company_alpha_build', 'yug_procurement', 'head', 'procurement'),
                    $this->member('ural_lead', 'urallead.holding@sim.flexcrm.test', 'Sergey Nikitin', 'company_beta_branch', 'ural_site', 'head', 'branch_director', ['holding_hq']),
                    $this->member('qa_lead', 'qa.holding@sim.flexcrm.test', 'Tatiana Melnik', 'company_beta_branch', 'ural_qa', 'head', 'pto_engineer'),
                    $this->member('sub_mep', 'sub.mep@sim.flexcrm.test', 'Subcontractor MEP Lead', 'company_alpha_build', 'yug_mep', 'member', 'subcontractor'),
                    $this->member('sub_conc', 'sub.concrete@sim.flexcrm.test', 'Subcontractor Concrete Lead', 'company_alpha_build', 'yug_concrete', 'member', 'subcontractor'),
                    $this->member('acct_hq', 'acct.hq@sim.flexcrm.test', 'Irina Fedorova', 'holding_hq', 'hq_audit', 'deputy', 'accountant'),
                    $this->member('acct_ural', 'acct.ural@sim.flexcrm.test', 'Ksenia Titova', 'company_beta_branch', 'ural_site', 'member', 'accountant'),
                    $this->member('pto_1', 'pto1.holding@sim.flexcrm.test', 'Oleg Zaytsev', 'company_beta_branch', 'ural_qa', 'member', 'pto_engineer'),
                    $this->member('safety_1', 'safety.holding@sim.flexcrm.test', 'Denis Pavlov', 'holding_hq', 'hq_board', 'member', 'safety_officer'),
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
        return [
            'name' => 'cross_account_accountant',
            'title' => 'Cross-Account Accountant (2 physical DBs acc_alpha + acc_beta, shared cp_identities.id H1-H4)',
            'db_count' => 2,
            'org_mode' => 'single',
            'base_plan_version' => 'smb_pro@2026-01',
            'billing_cycle' => 'monthly',
            'funding_mode' => $funding,
            'vertical_slots' => ['app:construction'],
            'addon_slots' => [],
            'quota_overrides' => ['crm.companies.max' => '1', 'org.departments.max' => '10', 'org.seats.max' => '15', 'storage.active_bytes' => '53687091200'],
            'topology_summary' => ['accounts' => 2, 'shared_cp_identities' => 1, 'cp_hotpath_queries' => 0],
            'accounts' => [
                [
                    'account_key' => 'acc_alpha',
                    'slug_prefix' => 'sim-alpha',
                    'display_name' => 'Alpha Stroy LLC',
                    'org_mode' => 'single',
                    'owner' => $this->owner('owner.alpha@sim.flexcrm.test', '+79994000001', 'Alexandr Alpha'),
                    'initial_companies' => [$this->company('alpha_hq', null, 'Alpha Stroy LLC', 'legal_entity', '7704000101', '770401001', '1027704000101', true)],
                    'departments' => [$this->dept('alpha_acc', 'alpha_hq', null, 'Alpha Accounting', 1)],
                    'members' => [],
                    'vertical_metadata' => [],
                ],
                [
                    'account_key' => 'acc_beta',
                    'slug_prefix' => 'sim-beta',
                    'display_name' => 'Beta Project LLC',
                    'org_mode' => 'single',
                    'owner' => $this->owner('owner.beta@sim.flexcrm.test', '+79994000002', 'Boris Beta'),
                    'initial_companies' => [$this->company('beta_hq', null, 'Beta Project LLC', 'legal_entity', '7704000202', '770401002', '1027704000202', true)],
                    'departments' => [$this->dept('beta_acc', 'beta_hq', null, 'Beta Finance', 1)],
                    'members' => [],
                    'vertical_metadata' => [],
                ],
            ],
            'shared_actors' => [[
                'key' => 'external_accountant',
                'email' => 'accountant.cross@sim.flexcrm.test',
                'phone' => '+79994000099',
                'full_name' => 'Elena Smirnova',
                'memberships' => [
                    'acc_alpha' => ['company_code' => 'alpha_hq', 'department_code' => 'alpha_acc', 'dept_role' => 'head', 'company_role' => 'accountant_viewer'],
                    'acc_beta' => ['company_code' => 'beta_hq', 'department_code' => 'beta_acc', 'dept_role' => 'head', 'company_role' => 'account_admin'],
                ],
            ]],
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
