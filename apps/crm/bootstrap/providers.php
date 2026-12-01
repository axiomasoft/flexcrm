<?php

declare(strict_types=1);

use App\Tenancy\TenantRuntimeServiceProvider;
use FlexCrm\Modules\AccessControl\Infrastructure\AccessControlServiceProvider;
use FlexCrm\Modules\Attendance\Infrastructure\AttendanceServiceProvider;
use FlexCrm\Modules\Calendar\Infrastructure\CalendarServiceProvider;
use FlexCrm\Modules\Crm\Infrastructure\Providers\CrmBaseServiceProvider;
use FlexCrm\Modules\Crm\Infrastructure\Providers\CrmSalesServiceProvider;
use FlexCrm\Modules\Crm\Infrastructure\Providers\CrmTimelineServiceProvider;
use FlexCrm\Modules\Crm\Presentation\Http\Routes\CrmApiServiceProvider;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Providers\DynamicProcessesServiceProvider;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Providers\SmartProcessesServiceProvider;
use FlexCrm\Modules\OrgStructure\Infrastructure\OrgStructureServiceProvider;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\TasksAdvancedServiceProvider;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\TasksCoreServiceProvider;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\WakeupAndViewsServiceProvider;
use FlexCrm\Modules\Tasks\Presentation\Http\Routes\SavedViewRoutesServiceProvider;
use FlexCrm\Modules\TenantCommerce\Infrastructure\TenantCommerceServiceProvider;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalHostServiceProvider;
use FlexCrm\Verticals\Construction\Infrastructure\ConstructionServiceProvider;
use Tenant\Laravel\TenantServiceProvider;

// The scaffold's lockfile has no App namespace mapping.
require_once dirname(__DIR__).'/app/Tenancy/TenantRuntimeServiceProvider.php';
require_once dirname(__DIR__).'/app/Http/Middleware/EnsureFeatureLicensed.php';
require_once dirname(__DIR__, 3).'/modules/crm/OrgStructure/src/Infrastructure/OrgStructureServiceProvider.php';
require_once dirname(__DIR__, 3).'/modules/crm/AccessControl/src/Infrastructure/AccessControlServiceProvider.php';

require_once dirname(__DIR__, 3).'/modules/crm/Tasks/src/Infrastructure/Providers/WakeupAndViewsServiceProvider.php';
require_once dirname(__DIR__, 3).'/modules/crm/Tasks/src/Infrastructure/Providers/TasksCoreServiceProvider.php';
require_once dirname(__DIR__, 3).'/modules/crm/Tasks/src/Infrastructure/Providers/TasksAdvancedServiceProvider.php';

spl_autoload_register(static function (string $class): void {
    foreach (['Attendance', 'Calendar', 'Crm', 'DynamicProcesses', 'Tasks', 'VerticalHost'] as $module) {
        $prefix = 'FlexCrm\\Modules\\'.$module.'\\';
        if (str_starts_with($class, $prefix)) {
            $file = dirname(__DIR__, 3).'/modules/crm/'.$module.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    }
    if (str_starts_with($class, 'App\\Tenancy\\')) {
        $file = dirname(__DIR__).'/app/Tenancy/'.substr($class, strlen('App\\Tenancy\\')).'.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

return [
    TenantRuntimeServiceProvider::class,
    TenantServiceProvider::class,
    OrgStructureServiceProvider::class,
    AccessControlServiceProvider::class,
    CrmBaseServiceProvider::class,
    CrmSalesServiceProvider::class,
    WakeupAndViewsServiceProvider::class,
    TasksCoreServiceProvider::class,
    TasksAdvancedServiceProvider::class,
    DynamicProcessesServiceProvider::class,
    SmartProcessesServiceProvider::class,
    CrmTimelineServiceProvider::class,
    CrmApiServiceProvider::class,
    CalendarServiceProvider::class,
    AttendanceServiceProvider::class,
    SavedViewRoutesServiceProvider::class,
    TenantCommerceServiceProvider::class,
    ConstructionServiceProvider::class,
    VerticalHostServiceProvider::class,
];
