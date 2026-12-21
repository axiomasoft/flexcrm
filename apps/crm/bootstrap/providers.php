<?php

declare(strict_types=1);

use App\Tenancy\TenantRuntimeServiceProvider;
use FlexCrm\Modules\Access\Infrastructure\AccessModuleManifest;
use FlexCrm\Modules\Access\Infrastructure\AccessControlServiceProvider;
use FlexCrm\Modules\Attendance\Presentation\Manifest\AttendanceModuleManifest;
use FlexCrm\Modules\Boards\Infrastructure\BoardsModuleManifest;
use FlexCrm\Modules\Calendar\Infrastructure\CalendarServiceProvider;
use FlexCrm\Modules\Sales\Infrastructure\Marketing\CampaignDeliveryServiceProvider;
use FlexCrm\Modules\Sales\Infrastructure\Providers\CrmBaseServiceProvider;
use FlexCrm\Modules\Sales\Infrastructure\Providers\CrmSalesServiceProvider;
use FlexCrm\Modules\Sales\Infrastructure\Providers\CrmTimelineServiceProvider;
use FlexCrm\Modules\Sales\Presentation\Http\Routes\CrmApiServiceProvider;
use FlexCrm\Modules\Workflows\Infrastructure\Providers\WorkflowsServiceProvider;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Providers\SmartProcessesServiceProvider;
use FlexCrm\Modules\SmartProcesses\Infrastructure\SmartProcessesModuleManifest;
use FlexCrm\Modules\Organization\Infrastructure\OrganizationModuleManifest;
use FlexCrm\Modules\Organization\Infrastructure\OrgStructureServiceProvider;
use FlexCrm\Modules\Projects\Infrastructure\ProjectsModuleManifest;
use FlexCrm\Modules\Projects\Infrastructure\Providers\ProjectsServiceProvider;
use FlexCrm\Modules\SavedViews\Infrastructure\SavedViewsModuleManifest;
use FlexCrm\Modules\Settings\Infrastructure\SettingsModuleManifest;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\TasksAdvancedServiceProvider;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\TasksCoreServiceProvider;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\WakeupAndViewsServiceProvider;
use FlexCrm\Modules\Tasks\Infrastructure\TasksModuleManifest;
use FlexCrm\Modules\Commerce\Infrastructure\TenantCommerceServiceProvider;
use FlexCrm\Modules\Sites\Infrastructure\SitesServiceProvider;
use FlexCrm\Modules\EntityDirectory\Infrastructure\EntityDirectoryModuleManifest;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalHostServiceProvider;
use FlexCrm\Verticals\Construction\Infrastructure\ConstructionServiceProvider;
use Tenant\Laravel\TenantServiceProvider;

return [
    TenantRuntimeServiceProvider::class,
    TenantServiceProvider::class,
    OrgStructureServiceProvider::class,
    OrganizationModuleManifest::class,
    SettingsModuleManifest::class,
    EntityDirectoryModuleManifest::class,
    SavedViewsModuleManifest::class,
    ProjectsModuleManifest::class,
    BoardsModuleManifest::class,
    AccessModuleManifest::class,
    AccessControlServiceProvider::class,
    CrmBaseServiceProvider::class,
    CrmSalesServiceProvider::class,
    WakeupAndViewsServiceProvider::class,
    TasksModuleManifest::class,
    TasksCoreServiceProvider::class,
    ProjectsServiceProvider::class,
    TasksAdvancedServiceProvider::class,
    WorkflowsServiceProvider::class,
    SmartProcessesServiceProvider::class,
    SmartProcessesModuleManifest::class,
    CrmTimelineServiceProvider::class,
    CrmApiServiceProvider::class,
    CampaignDeliveryServiceProvider::class,
    CalendarServiceProvider::class,
    AttendanceModuleManifest::class,
    TenantCommerceServiceProvider::class,
    SitesServiceProvider::class,
    ConstructionServiceProvider::class,
    VerticalHostServiceProvider::class,
    App\Operations\OperationServiceProvider::class,
];
