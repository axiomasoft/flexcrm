<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Controllers;

use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Returns the backend-driven `ui-bootstrap/v1` shell configuration (tenant context, active/switchable roles,
 * permission-gated navigation sidebar tree, contextual top bars, and embedded section rails) from PG 19.
 */
final readonly class ShellBootstrapController
{
    public function __construct(
        private OrgTransaction $transactions,
        private PgConnectionResolver $connections,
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
            if ($activeCompanyName === '' && $companyList !== []) {
                $activeCompanyName = $companyList[0]['name'];
            }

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
            if ($accountName === '') {
                $accountName = $primaryCompanyName !== '' ? $primaryCompanyName : $activeCompanyName;
            }
            $accountSlug = (string) ($routeMeta['account_slug'] ?? '') ?: 'tenant';
            $subdomainHost = (string) ($routeMeta['subdomain_host'] ?? '') ?: $request->getHttpHost();

            $capabilitiesHash = hash('sha256', implode(':', [
                $proof->companyId(),
                $proof->roleId(),
                (string) $proof->roleRevision(),
                (string) $proof->policyEpoch(),
                implode(',', $proof->effectivePermissions()),
            ]));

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
                    'sidebar' => self::buildSidebar($proof),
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
