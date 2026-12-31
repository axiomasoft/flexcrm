<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Controllers;

use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\ShellNavigationExtension;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Infrastructure\Panels\CrossCellShellSnapshotLoader;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Returns the backend-driven `ui-bootstrap/v1` shell configuration (tenant context, active/switchable roles,
 * permission-gated navigation sidebar tree, contextual top bars, and embedded section rails) from PG 19.
 */
final readonly class ShellBootstrapController
{
    private const string ENTRY_ID_PATTERN = '/^[a-z][a-z0-9_-]{1,63}$/D';
    private const string INTERNAL_ROUTE_PATTERN = '/^\/[a-z][a-z0-9-]*(?:\/[a-z0-9_-]+)*$/D';
    private const string VERTICAL_ROUTE_PATTERN = '/^\/vertical\/[a-z][a-z0-9-]*(?:\/[a-z0-9_-]+)*$/D';
    private const string ICON_PATTERN = '/^[a-z][a-z0-9-]{0,63}$/D';

    /** @var array<string, string> */
    private const array SUPPORTED_ADAPTER_VERSIONS = [
        'manifest_schema_version' => '2.0',
        'adapter_version' => 'v1',
        'ui_schema_version' => 'aifina.ui/v2',
        'transport_version' => 'v1',
    ];

    /** @var list<string> */
    private const array ALLOWED_SURFACE_MODES = ['standard', 'embedded_rail', 'iframe'];

    /** @var list<string> */
    private const array ALLOWED_SECTION_GROUPS = ['secondary', 'more'];

    public function __construct(
        private OrgTransaction $transactions,
        private PgConnectionResolver $connections,
        private ?ShellNavigationExtension $navExtensions = null,
        private ?CrossCellShellSnapshotLoader $shellSnapshot = null,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        if (!$proof instanceof AccessProof) {
            throw OrganizationProblems::fromCode('unauthenticated', 401);
        }

        /** @var array<string, mixed> $routeMeta */
        $routeMeta = (array) $request->attributes->get('flexcrm.tenant_route_meta', []);

        $payload = $this->transactions->run(function () use ($proof, $routeMeta, $request): array {
            $db = $this->connections->connection();

            $user = $db->table('org.org_users')
                ->where('id', $proof->actorId())
                ->whereNull('deleted_at')
                ->first(['id', 'email', 'full_name', 'locale', 'timezone']);
            if ($user === null) {
                throw OrganizationProblems::fromCode('membership_revoked', 403);
            }

            $companies = $routeMeta['companies'] ?? $db->table('org.org_company_members as m')
                ->join('org.org_companies as c', 'c.id', '=', 'm.company_id')
                ->where('m.user_id', $proof->actorId())
                ->whereNull('m.deleted_at')
                ->whereNull('c.deleted_at')
                ->orderByDesc('m.is_default')
                ->orderBy('c.name')
                ->get(['c.id as company_id', 'c.name', 'c.is_primary'])
                ->all();

            $companyList = [];
            $activeCompanyName = '';
            $primaryCompanyName = '';
            foreach ($companies as $row) {
                $companyList[] = [
                    'company_id' => (string) $row->company_id,
                    'name' => (string) $row->name,
                ];
                if ((string) $row->company_id === $proof->companyId()) {
                    $activeCompanyName = (string) $row->name;
                }
                if ($row->is_primary) {
                    $primaryCompanyName = (string) $row->name;
                }
            }
            // Never substitute another visible company name when the proof company is not matched.

            $roles = $db->table('access.acc_user_role_assignments as a')
                ->join('access.acc_roles as r', 'r.id', '=', 'a.role_id')
                ->where('a.company_id', $proof->companyId())
                ->where('a.principal_type', 'user')
                ->where('a.principal_id', $proof->actorId())
                ->whereNull('a.revoked_at')
                ->whereRaw('(a.expires_at IS NULL OR a.expires_at > pg_catalog.clock_timestamp())')
                ->where('r.azguard_panel', 'crm')
                ->whereNull('r.deleted_at')
                ->where('r.is_archived', false)
                ->orderByDesc('a.is_default')
                ->orderBy('r.hierarchy_rank')
                ->get(['r.id as role_id', 'r.code', 'r.name'])
                ->all();

            $switchableRoles = [];
            $activeRoleName = (string) ($routeMeta['active_role_name'] ?? '');
            foreach ($roles as $role) {
                $switchableRoles[] = [
                    'role_id' => (string) $role->role_id,
                    'code' => (string) $role->code,
                    'name' => (string) $role->name,
                ];
                if ((string) $role->role_id === $proof->roleId()) {
                    $activeRoleName = (string) $role->name;
                }
            }
            if ($activeRoleName === '') {
                $activeRoleName = 'Пользователь';
            }

            $accountName = (string) ($routeMeta['account_name'] ?? '');
            if ($accountName === '' && $activeCompanyName !== '') {
                $accountName = $primaryCompanyName !== '' ? $primaryCompanyName : $activeCompanyName;
            }
            $accountSlug = (string) ($routeMeta['account_slug'] ?? '') ?: 'tenant';
            $subdomainHost = (string) ($routeMeta['subdomain_host'] ?? '') ?: $request->getHttpHost();

            $baseSidebar = self::buildSidebar($proof);
            $crossCell = self::projectCrossCellPlacements($proof, $this->shellSnapshot ?? new CrossCellShellSnapshotLoader(), $baseSidebar);
            $withCrossCell = [...$baseSidebar, ...$crossCell];
            $projected = self::projectVerticalEntries($proof, $this->navExtensions, $withCrossCell);
            $sidebar = [...$withCrossCell, ...$projected];

            $hashParts = [
                $proof->companyId(),
                $proof->roleId(),
                (string) $proof->roleRevision(),
                (string) $proof->policyEpoch(),
                implode(',', $proof->effectivePermissions()),
            ];
            if ($crossCell !== []) {
                $xcellTokens = array_map(
                    static fn (array $item): string => (string) $item['id'].'='.(string) $item['route'],
                    $crossCell,
                );
                sort($xcellTokens);
                $hashParts[] = 'xcell:'.implode(',', $xcellTokens);
            }
            if ($projected !== []) {
                $extTokens = array_map(
                    static fn (array $item): string => (string) $item['id'].'='.(string) $item['route'],
                    $projected,
                );
                sort($extTokens);
                $hashParts[] = 'ext:'.implode(',', $extTokens);
            }
            $capabilitiesHash = hash('sha256', implode(':', $hashParts));

            return [
                'schema_version' => 'ui-bootstrap/v1',
                'tenant' => [
                    'account_id' => $proof->accountId(),
                    'slug' => $accountSlug,
                    'display_name' => $accountName,
                    'logo_text' => self::initials($accountName),
                    'subdomain_host' => $subdomainHost,
                    'theme_patch' => null,
                ],
                'context' => [
                    'company_id' => $proof->companyId(),
                    'company_name' => $activeCompanyName,
                    'companies' => $companyList,
                    'active_role_id' => $proof->roleId(),
                    'active_role_name' => $activeRoleName,
                    'switchable_roles' => $switchableRoles,
                    'locale' => (string) ($user->locale ?? 'ru-RU'),
                    'timezone' => (string) ($user->timezone ?? 'Europe/Moscow'),
                    'ui_capabilities_hash' => $capabilitiesHash,
                    'role_epoch' => max(1, $proof->sessionEpoch(), $proof->accessEpoch()),
                ],
                'navigation' => [
                    'default_route' => '/messenger/chats',
                    'sidebar' => $sidebar,
                ],
                'topbar_actions' => [
                    'global_search_enabled' => true,
                    'notifications_unread' => 0,
                ],
            ];
        });

        return new JsonResponse($payload, 200, ['Cache-Control' => 'no-store']);
    }

    /** @return list<array<string, mixed>> */
    private static function buildSidebar(AccessProof $proof): array
    {
        $canAdminAccess = $proof->allows('access.roles.view')
            || $proof->allows('access.roles.manage')
            || $proof->allows('org.settings.read')
            || $proof->allows('org.companies.manage');

        $sidebar = [
            [
                'id' => 'my-day',
                'type' => 'item',
                'section_group' => 'primary',
                'title' => 'Мой день',
                'icon' => 'calendar-check',
                'route' => '/my-day/today',
                'top_menu' => [
                    ['id' => 'today', 'title' => 'Сегодня', 'route' => '/my-day/today', 'priority' => 100],
                    ['id' => 'inbox', 'title' => 'Входящие', 'route' => '/my-day/inbox', 'priority' => 90],
                    ['id' => 'approvals', 'title' => 'Согласования', 'route' => '/my-day/approvals', 'priority' => 80],
                ],
            ],
            [
                'id' => 'teamwork',
                'type' => 'group',
                'section_group' => 'primary',
                'title' => 'Совместная работа',
                'icon' => 'layers',
                'default_expanded' => true,
                'children' => [
                    [
                        'id' => 'messenger',
                        'type' => 'item',
                        'title' => 'Мессенджер',
                        'icon' => 'message-circle',
                        'route' => '/messenger/chats',
                        'surface_mode' => 'embedded_rail',
                        'pinned' => true,
                        'workspace_rail' => [
                            'mode' => 'embedded_vertical_tabs',
                            'tabs' => [
                                ['id' => 'chats', 'title' => 'Все', 'icon' => 'message-circle', 'route' => '/messenger/chats'],
                                ['id' => 'tasks', 'title' => 'Задачи', 'icon' => 'check-square', 'route' => '/messenger/tasks'],
                            ],
                        ],
                    ],
                    [
                        'id' => 'feed',
                        'type' => 'item',
                        'title' => 'Лента',
                        'icon' => 'newspaper',
                        'route' => '/feed/all',
                        'quick_create' => ['title' => 'Новое сообщение', 'action' => 'feed.create_post'],
                        'top_menu' => [
                            ['id' => 'all', 'title' => 'Все публикации', 'route' => '/feed/all', 'priority' => 100],
                            ['id' => 'groups', 'title' => 'Мои группы', 'route' => '/feed/groups', 'priority' => 90],
                            ['id' => 'ack', 'title' => 'К ознакомлению', 'route' => '/feed/ack', 'priority' => 80],
                        ],
                    ],
                    [
                        'id' => 'drive',
                        'type' => 'item',
                        'title' => 'Диск',
                        'icon' => 'hard-drive',
                        'route' => '/drive/files',
                        'pinned' => true,
                    ],
                    [
                        'id' => 'projects',
                        'type' => 'item',
                        'title' => 'Проекты',
                        'icon' => 'folder',
                        'route' => '/work/projects',
                        'pinned' => true,
                    ],
                ],
            ],
            [
                'id' => 'work',
                'type' => 'item',
                'section_group' => 'primary',
                'title' => 'Задачи',
                'icon' => 'check-square',
                'route' => '/work/tasks',
                'top_menu' => [
                    ['id' => 'tasks', 'title' => 'Задачи', 'route' => '/work/tasks', 'priority' => 100],
                    ['id' => 'projects', 'title' => 'Проекты', 'route' => '/work/projects', 'priority' => 90],
                ],
            ],
            [
                'id' => 'sales',
                'type' => 'item',
                'section_group' => 'primary',
                'title' => 'Продажи',
                'icon' => 'briefcase',
                'route' => '/sales/deals',
                'quick_create' => ['title' => 'Новая сделка', 'action' => 'crm.create_deal'],
                'top_menu' => [
                    [
                        'id' => 'deals',
                        'title' => 'Сделки',
                        'route' => '/sales/deals',
                        'priority' => 100,
                        'children' => [
                            ['id' => 'deals-pipeline', 'title' => 'Воронка продаж', 'route' => '/sales/deals'],
                            ['id' => 'deals-list', 'title' => 'Реестр сделок', 'route' => '/sales/deals/list'],
                        ],
                    ],
                    ['id' => 'leads', 'title' => 'Обращения', 'route' => '/sales/inquiries', 'priority' => 95],
                    [
                        'id' => 'clients',
                        'title' => 'Клиенты',
                        'route' => '/sales/clients',
                        'priority' => 90,
                        'children' => [
                            ['id' => 'contacts', 'title' => 'Контакты', 'route' => '/sales/clients'],
                            ['id' => 'companies', 'title' => 'Компании', 'route' => '/sales/clients/companies'],
                        ],
                    ],
                    ['id' => 'analytics', 'title' => 'Аналитика', 'route' => '/sales/analytics', 'priority' => 60],
                ],
            ],
        ];

        if ($canAdminAccess) {
            $adminTopMenu = [
                ['id' => 'org', 'title' => 'Организация', 'route' => '/admin/organization', 'priority' => 100],
            ];
            if ($proof->allows('access.roles.view') || $proof->allows('access.roles.manage')) {
                $adminTopMenu[] = ['id' => 'access', 'title' => 'Доступ и роли', 'route' => '/admin/access', 'priority' => 90];
            }
            $adminTopMenu[] = ['id' => 'settings', 'title' => 'Настройки', 'route' => '/admin/settings', 'priority' => 20];

            $sidebar[] = [
                'id' => 'admin',
                'type' => 'item',
                'section_group' => 'secondary',
                'title' => 'Управление',
                'icon' => 'shield',
                'route' => '/admin/organization',
                'top_menu' => $adminTopMenu,
            ];
        }

        if ($proof->allows('analytics.reports.read') || $proof->allows('access.roles.view')) {
            $sidebar[] = [
                'id' => 'bi',
                'type' => 'item',
                'section_group' => 'more',
                'title' => 'BI Конструктор',
                'icon' => 'bar-chart-3',
                'route' => '/bi/dashboards',
                'top_menu' => [
                    ['id' => 'dashboards', 'title' => 'Дашборды', 'route' => '/bi/dashboards', 'priority' => 100],
                    ['id' => 'datasets', 'title' => 'Наборы данных', 'route' => '/bi/datasets', 'priority' => 90],
                ],
            ];
        }

        return $sidebar;
    }

    /**
     * Projects cross-cell AOT placements (`messenger`, `files`, `feed`, `ai`) from
     * `contracts/crm/shell-bootstrap-snapshot.json` via `AppPlacementRegistry` without
     * importing cross-cell PHP classes or duplicating existing sidebar routes.
     *
     * @param list<array<string, mixed>> $existingSidebar
     * @return list<array<string, mixed>>
     */
    private static function projectCrossCellPlacements(
        AccessProof $proof,
        CrossCellShellSnapshotLoader $loader,
        array $existingSidebar,
    ): array {
        $snapshot = $loader->load();
        $payload = $snapshot['placements']->toUiBootstrapPayload(
            permissionChecker: static fn (string $permission): bool => $proof->allows($permission),
        );

        $seenIds = [];
        $seenRoutes = [];
        self::collectExistingKeys($existingSidebar, $seenIds, $seenRoutes);

        $iconByItemId = [];
        foreach ($snapshot['navigation']->items() as $navItem) {
            if ($navItem->icon !== null && preg_match(self::ICON_PATTERN, $navItem->icon) === 1) {
                $iconByItemId[$navItem->id] = $navItem->icon;
            }
        }

        $projected = [];
        foreach ($payload['placements'] as $placement) {
            $slot = $placement['slot'];
            if ($slot !== 'left_nav_primary' && $slot !== 'left_nav_apps') {
                continue;
            }

            $rawId = $placement['placementId'];
            $id = str_replace('.', '-', $rawId);
            $route = $placement['entrypoint'];
            $title = trim($placement['title']);

            if (preg_match(self::ENTRY_ID_PATTERN, $id) !== 1) {
                continue;
            }
            if ($title === '' || mb_strlen($title, 'UTF-8') > 80 || preg_match('/[\x00-\x1f\x7f]/', $title) === 1) {
                continue;
            }
            if (preg_match(self::INTERNAL_ROUTE_PATTERN, $route) !== 1) {
                continue;
            }
            if (isset($seenIds[$id]) || isset($seenRoutes[$route])) {
                continue;
            }

            $entry = [
                'id' => $id,
                'type' => 'item',
                'section_group' => $slot === 'left_nav_primary' ? 'primary' : 'more',
                'title' => $title,
                'route' => $route,
            ];
            if (isset($iconByItemId[$rawId])) {
                $entry['icon'] = $iconByItemId[$rawId];
            }

            $seenIds[$id] = true;
            $seenRoutes[$route] = true;
            $projected[] = $entry;
        }

        return $projected;
    }

    /**
     * Projects verified read-only vertical entries into the sidebar without duplicates, top_menu clones,
     * quick_create actions, unsafe routes, or incompatible adapter versions. Fails closed on errors.
     *
     * @param list<array<string, mixed>> $existingSidebar
     * @return list<array<string, mixed>>
     */
    private static function projectVerticalEntries(
        AccessProof $proof,
        ?ShellNavigationExtension $navExtensions,
        array $existingSidebar,
    ): array {
        if ($navExtensions === null) {
            return [];
        }

        try {
            $candidates = $navExtensions->navigationEntries($proof);
        } catch (\Throwable) {
            return [];
        }

        $seenIds = [];
        $seenRoutes = [];
        self::collectExistingKeys($existingSidebar, $seenIds, $seenRoutes);

        $projected = [];
        foreach ($candidates as $candidate) {
            if (array_key_exists('compatibility', $candidate)) {
                if (!self::isCompatibleVersionTuple($candidate['compatibility'])) {
                    continue;
                }
            }

            $id = $candidate['id'] ?? null;
            $title = $candidate['title'] ?? null;
            $route = $candidate['route'] ?? null;
            if (!is_string($id) || preg_match(self::ENTRY_ID_PATTERN, $id) !== 1) {
                continue;
            }
            if (!is_string($title)) {
                continue;
            }
            $cleanTitle = trim($title);
            if ($cleanTitle === '' || mb_strlen($cleanTitle, 'UTF-8') > 80 || preg_match('/[\x00-\x1f\x7f]/', $cleanTitle) === 1) {
                continue;
            }
            if (!is_string($route) || preg_match(self::VERTICAL_ROUTE_PATTERN, $route) !== 1) {
                continue;
            }
            if (isset($seenIds[$id]) || isset($seenRoutes[$route])) {
                continue;
            }

            $sectionGroup = $candidate['section_group'] ?? 'secondary';
            if (!is_string($sectionGroup) || !in_array($sectionGroup, self::ALLOWED_SECTION_GROUPS, true)) {
                $sectionGroup = 'secondary';
            }

            $entry = [
                'id' => $id,
                'type' => 'item',
                'section_group' => $sectionGroup,
                'title' => $cleanTitle,
                'route' => $route,
            ];

            $icon = $candidate['icon'] ?? null;
            if (is_string($icon) && preg_match(self::ICON_PATTERN, $icon) === 1) {
                $entry['icon'] = $icon;
            }

            $surfaceMode = $candidate['surface_mode'] ?? null;
            if (is_string($surfaceMode) && in_array($surfaceMode, self::ALLOWED_SURFACE_MODES, true)) {
                $entry['surface_mode'] = $surfaceMode;
            }

            // Never project top_menu, quick_create, children, commands, or arbitrary keys into F1 navigation.
            $seenIds[$id] = true;
            $seenRoutes[$route] = true;
            $projected[] = $entry;
        }

        usort(
            $projected,
            static fn (array $a, array $b): int => $a['id'] <=> $b['id'],
        );

        return $projected;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param array<string, bool> $seenIds
     * @param array<string, bool> $seenRoutes
     */
    private static function collectExistingKeys(array $entries, array &$seenIds, array &$seenRoutes): void
    {
        foreach ($entries as $entry) {
            if (isset($entry['id']) && is_string($entry['id'])) {
                $seenIds[$entry['id']] = true;
            }
            if (isset($entry['route']) && is_string($entry['route'])) {
                $seenRoutes[$entry['route']] = true;
            }
            if (isset($entry['children']) && is_array($entry['children']) && array_is_list($entry['children'])) {
                /** @var list<array<string, mixed>> $children */
                $children = $entry['children'];
                self::collectExistingKeys($children, $seenIds, $seenRoutes);
            }
        }
    }

    private static function isCompatibleVersionTuple(mixed $tuple): bool
    {
        if (!is_array($tuple)) {
            return false;
        }
        foreach (self::SUPPORTED_ADAPTER_VERSIONS as $key => $expected) {
            $value = $tuple[$key] ?? null;
            if (!is_string($value) || $value !== $expected) {
                return false;
            }
        }

        return true;
    }

    private static function initials(string $name): string
    {
        $words = preg_split('/[\s«»"()-]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $chars = '';
        foreach (array_slice($words, 0, 2) as $word) {
            $chars .= mb_strtoupper(mb_substr($word, 0, 1, 'UTF-8'), 'UTF-8');
        }

        return $chars !== '' ? $chars : 'FX';
    }
}
