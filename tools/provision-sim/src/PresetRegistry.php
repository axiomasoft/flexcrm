<?php

declare(strict_types=1);

namespace FlexCrm\Tools\ProvisionSim;

use FlexCrm\Modules\AccessControl\Domain\SystemRoleCode;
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

    /** @return list<string> */
    public static function systemRoles(): array
    {
        if (!enum_exists(SystemRoleCode::class)) {
            require_once dirname(__DIR__, 3).'/modules/crm-core/AccessControl/src/Domain/SystemRoleCode.php';
        }

        return array_column(SystemRoleCode::cases(), 'value');
    }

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

        $definition['system_roles'] = self::systemRoles();
        foreach ($definition['accounts'] as &$account) {
            $plan = $account['plan'] ?? $definition;
            $slots = ['plan' => $plan['base_plan_version']];
            foreach ($plan['vertical_slots'] as $slot) {
                $slots[$slot] = str_replace(':', '.', $slot).'_enterprise@1';
            }
            $account['tariff_slots'] = $slots;
            $account['owner_role'] = SystemRoleCode::CompanyOwner->value;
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
                'tasks.dynamic_workflows' => true, 'tasks.approvals' => true, 'vaulter.collab' => true,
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
