<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Infrastructure;

use FlexCrm\Sdk\Access\PermissionScopes;
use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\SmartProcesses\Application\Actions\CreateBlueprintAction;
use FlexCrm\Modules\SmartProcesses\Application\Actions\CreateSmartRecordAction;
use FlexCrm\Modules\SmartProcesses\Application\Actions\DefineCustomFieldAction;
use FlexCrm\Modules\SmartProcesses\Application\Actions\DeleteSmartRecordAction;
use FlexCrm\Modules\SmartProcesses\Application\Actions\EvolveSmartProcessSchemaAction;
use FlexCrm\Modules\SmartProcesses\Application\Actions\InstantiateBlueprintAction;
use FlexCrm\Modules\SmartProcesses\Application\Actions\MoveSmartRecordStageAction;
use FlexCrm\Modules\SmartProcesses\Application\Actions\UpdateCardLayoutAction;
use FlexCrm\Modules\SmartProcesses\Application\Actions\UpdateSmartRecordAction;
use FlexCrm\Modules\SmartProcesses\Application\Queries\DescribeSmartProcessTypeQuery;
use FlexCrm\Modules\SmartProcesses\Application\Queries\GetSmartRecordCardQuery;
use FlexCrm\Modules\SmartProcesses\Application\Queries\ListEntitySchemaQuery;
use FlexCrm\Modules\SmartProcesses\Application\Queries\ListSmartProcessTypesQuery;
use FlexCrm\Modules\SmartProcesses\Application\Queries\SearchSmartRecordsQuery;
use FlexCrm\Modules\SmartProcesses\Application\Services\BlueprintInstantiationService;
use FlexCrm\Modules\SmartProcesses\Application\Services\CustomFieldIndexSynchronizer;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\BlueprintRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CardLayoutRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldDefinitionRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldFlsPolicyRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldIndexRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessRecordRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessTypeRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Services\CustomFieldValueNormalizer;
use FlexCrm\Modules\SmartProcesses\Domain\Services\FormulaAstValidator;
use FlexCrm\Modules\SmartProcesses\Domain\Services\StageGateFlsConflictValidator;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence\PgBlueprintRepository;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence\PgCardLayoutRepository;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence\PgCustomFieldDefinitionRepository;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence\PgCustomFieldFlsPolicyRepository;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence\PgCustomFieldIndexRepository;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence\PgSmartProcessRecordRepository;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence\PgSmartProcessTypeRepository;
use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\CellModuleManifest;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

/**
 * SmartProcesses & ConstructorSDK module manifest + composition root
 * (`flexcrm/mod-smart-processes`, schema `smart_process`, 14 MCP tools: 9 `sp_*` + 5 `constructors_*`).
 */
final class SmartProcessesModuleManifest extends ServiceProvider implements CellModuleManifest, PermissionCatalogContributor
{
    public const string WORK_CALENDAR_READER_BINDING = 'flexcrm.calendar.work_calendar_reader';

    private const string TENANT_CONNECTION = 'tenant';

    public function __construct(mixed $app = null)
    {
        if ($app instanceof Application) {
            parent::__construct($app);
        }
    }

    public function register(): void
    {
        $this->app->singleton(self::class, static fn (): self => new self());

        $tenant = static fn (Application $c): Closure => static fn (): ConnectionInterface => $c->make(DatabaseManager::class)->connection(self::TENANT_CONNECTION);

        $this->app->singleton(SmartProcessTypeRepository::class, static fn (Application $c): SmartProcessTypeRepository => new PgSmartProcessTypeRepository($tenant($c)));
        $this->app->singleton(SmartProcessRecordRepository::class, static fn (Application $c): SmartProcessRecordRepository => new PgSmartProcessRecordRepository($tenant($c)));
        $this->app->singleton(CustomFieldDefinitionRepository::class, static fn (Application $c): CustomFieldDefinitionRepository => new PgCustomFieldDefinitionRepository($tenant($c)));
        $this->app->singleton(CustomFieldIndexRepository::class, static fn (Application $c): CustomFieldIndexRepository => new PgCustomFieldIndexRepository($tenant($c)));
        $this->app->singleton(CustomFieldFlsPolicyRepository::class, static fn (Application $c): CustomFieldFlsPolicyRepository => new PgCustomFieldFlsPolicyRepository($tenant($c)));
        $this->app->singleton(CardLayoutRepository::class, static fn (Application $c): CardLayoutRepository => new PgCardLayoutRepository($tenant($c)));
        $this->app->singleton(BlueprintRepository::class, static fn (Application $c): BlueprintRepository => new PgBlueprintRepository($tenant($c)));

        $this->app->singleton(CustomFieldValueNormalizer::class);
        $this->app->singleton(FormulaAstValidator::class);
        $this->app->singleton(StageGateFlsConflictValidator::class);
        $this->app->singleton(CustomFieldIndexSynchronizer::class);

        $this->app->singleton(BlueprintInstantiationService::class, static function (Application $c): BlueprintInstantiationService {
            $reader = $c->bound(self::WORK_CALENDAR_READER_BINDING)
                ? $c->make(self::WORK_CALENDAR_READER_BINDING)
                : static fn (string $companyId, DateTimeImmutable $day): bool => (int) $day->format('N') <= 5;

            return new BlueprintInstantiationService(is_object($reader) ? $reader : null);
        });

        $this->app->singleton(EvolveSmartProcessSchemaAction::class, static function (Application $c): EvolveSmartProcessSchemaAction {
            $actionClass = 'FlexCrm\\Modules\\EntityDirectory\\Application\\Actions\\RegisterRuntimeEntityTypeAction';
            $inputClass = 'FlexCrm\\Modules\\EntityDirectory\\Application\\Actions\\RegisterRuntimeEntityTypeInput';

            /** @var (Closure(string, string, string, OperationContext): bool)|null $registerRuntimeEntityType */
            $registerRuntimeEntityType = ($c->bound($actionClass) && class_exists($inputClass))
                ? static function (string $slug, string $titleSingular, string $titlePlural, OperationContext $ctx) use ($c, $actionClass, $inputClass): bool {
                    $action = $c->make($actionClass);
                    $input = new $inputClass(
                        slug: $slug,
                        titleSingular: $titleSingular,
                        titlePlural: $titlePlural,
                    );
                    $result = $action->execute($input, $ctx);

                    return $result->typeKey === 'sp.'.$slug;
                }
                : null;

            return new EvolveSmartProcessSchemaAction(
                types: $c->make(SmartProcessTypeRepository::class),
                flsPolicies: $c->make(CustomFieldFlsPolicyRepository::class),
                registerRuntimeEntityType: $registerRuntimeEntityType,
                conflictValidator: $c->make(StageGateFlsConflictValidator::class),
            );
        });

        foreach ($this->operationClasses() as $operation) {
            if ($operation === EvolveSmartProcessSchemaAction::class) {
                continue;
            }
            $this->app->singleton($operation);
        }
    }

    public function moduleSlug(): string
    {
        return 'smart-processes';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-smart-processes';
    }

    public function ownedSchemas(): array
    {
        return ['smart_process'];
    }

    public function operationClasses(): array
    {
        return [
            ListSmartProcessTypesQuery::class,
            DescribeSmartProcessTypeQuery::class,
            SearchSmartRecordsQuery::class,
            GetSmartRecordCardQuery::class,
            CreateSmartRecordAction::class,
            UpdateSmartRecordAction::class,
            MoveSmartRecordStageAction::class,
            DeleteSmartRecordAction::class,
            EvolveSmartProcessSchemaAction::class,
            ListEntitySchemaQuery::class,
            DefineCustomFieldAction::class,
            UpdateCardLayoutAction::class,
            CreateBlueprintAction::class,
            InstantiateBlueprintAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return self::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [self::class];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }

    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'smart_process.type.view',
                domain: 'smart_process',
                title: 'View smart-process types and schemas',
                description: 'Allows listing and describing dynamic smart processes and entity custom-field schemas.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'smart_process.record.view',
                domain: 'smart_process',
                title: 'View smart-process records',
                description: 'Allows searching records through leakproof sidecar indexes and reading FLS-projected cards.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'smart_process.record.create',
                domain: 'smart_process',
                title: 'Create smart-process records',
                description: 'Allows creating records inside dynamic smart processes.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'smart_process.record.edit',
                domain: 'smart_process',
                title: 'Edit smart-process records',
                description: 'Allows updating records inside dynamic smart processes.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'smart_process.record.move_stage',
                domain: 'smart_process',
                title: 'Move smart-process record stage',
                description: 'Allows transitioning smart-process records across pipeline stages.',
                supportedScopes: PermissionScopes::WORKSPACE,
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'smart_process.record.delete',
                domain: 'smart_process',
                title: 'Delete smart-process records',
                description: 'Allows deleting smart-process records and purging their sidecar indexes.',
                supportedScopes: PermissionScopes::WORKSPACE,
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'smart_process.schema.manage',
                domain: 'smart_process',
                title: 'Manage smart-process schemas and custom fields',
                description: 'Allows evolving sp.<slug> types, defining custom fields, and configuring stage gates/FLS.',
                supportedScopes: PermissionScopes::WORKSPACE,
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'smart_process.layout.manage',
                domain: 'smart_process',
                title: 'Manage CardLayouts',
                description: 'Allows configuring CardLayout profiles per entity type, pipeline, and role.',
                supportedScopes: PermissionScopes::WORKSPACE,
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'smart_process.blueprint.manage',
                domain: 'smart_process',
                title: 'Manage blueprints',
                description: 'Allows creating task and project template blueprints.',
                supportedScopes: PermissionScopes::WORKSPACE,
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'smart_process.blueprint.instantiate',
                domain: 'smart_process',
                title: 'Instantiate blueprints',
                description: 'Allows instantiating task and project blueprints with work-calendar date calculations.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
