<?php

declare(strict_types=1);

use FlexCrm\Modules\Feed\Infrastructure\SocKit\AnnouncementSurfaceProvider;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\CompanySurfaceProvider;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\DepartmentSurfaceProvider;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\FeedPanelProvider;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\GroupSurfaceProvider;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\HoldingSurfaceProvider;

return [
    'storage' => [
        'rls_mode' => 'enforced',
        'rls_role' => 'comms_social_runtime',
        'deployments' => [
            'pgsql' => [
                'cluster' => env('SOCKIT_PG_CLUSTER', 'flexcrm-tenant'),
                'endpoint' => ['host' => env('DB_HOST', '127.0.0.1'), 'port' => (int) env('DB_PORT', 5432)],
                'aliases' => [],
            ],
        ],
    ],
    'ids' => ['strategy' => 'uuid7'],
    'panels' => [FeedPanelProvider::class],
    'surfaces' => [
        CompanySurfaceProvider::class, DepartmentSurfaceProvider::class, GroupSurfaceProvider::class,
        AnnouncementSurfaceProvider::class, HoldingSurfaceProvider::class,
    ],
    'modules' => ['enabled' => FeedPanelProvider::MODULES],
    'privacy' => [
        'floor' => [
            'allowed_scopes' => ['direct', 'group', 'contour'],
            'default_scope' => 'contour',
            'max_scope' => 'contour',
            'minor_default_scope' => 'direct',
            'minor_max_scope' => 'group',
            'contour_levels' => ['department', 'company', 'holding'],
        ],
    ],
];
