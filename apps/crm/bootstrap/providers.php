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
