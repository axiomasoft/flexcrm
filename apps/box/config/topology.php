<?php

declare(strict_types=1);

return [
    'topology' => 'modular-box',
    'app_slugs' => ['box'],
    'routes' => [
        'access.*' => 'local',
        'ai.*' => 'local',
        'attendance.*' => 'local',
        'audit.*' => 'local',
        'boards.*' => 'local',
        'box.*' => 'local',
        'calendar.*' => 'local',
        'cms.*' => 'local',
        'commerce.*' => 'local',
        'crm.*' => 'local',
        'entities.*' => 'local',
        'feed.*' => 'local',
        'files.*' => 'local',
        'messenger.*' => 'local',
        'notifications.*' => 'local',
        'org.*' => 'local',
        'projects.*' => 'local',
        'sales.*' => 'local',
        'settings.*' => 'local',
        'sites.*' => 'local',
        'smart_process.*' => 'local',
        'tasks.*' => 'local',
        'views.*' => 'local',
        'workflows.*' => 'local',
    ],
];
