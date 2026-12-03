<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure;

use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewExecutorRegistry;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupDispatcher;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\EntityFieldDefinition;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemoryEntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Infrastructure\SavedViewsModuleManifest;
use FlexCrm\Modules\Tasks\Infrastructure\Panels\TasksSavedViewEntityExecutor;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\TasksCoreServiceProvider;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use FlexCrm\Sdk\Entity\EntityTypeContributor;
use FlexCrm\Sdk\Entity\EntityTypeDescriptor;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Entity\RetentionProfile;
use FlexCrm\Sdk\ModuleManifest;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

/**
 * Declarative `Tasks` module manifest consuming `SavedViews` and `WakeupDispatcher`
 * instead of owning generic SavedViews / Wakeup subsystems.
 */
final class TasksModuleManifest extends ServiceProvider implements ModuleManifest, EntityTypeContributor
{
    public const string WAKEUP_HANDLERS_TAG = SavedViewsModuleManifest::WAKEUP_HANDLERS_TAG;

    public function __construct(mixed $app = null)
    {
        if ($app instanceof Application) {
            parent::__construct($app);
        }
    }

    public function register(): void
    {
        $this->app->singleton(self::class, static fn (): self => new self());

        $this->app->singleton(
            TasksSavedViewEntityExecutor::class,
            static fn (Application $c): TasksSavedViewEntityExecutor => new TasksSavedViewEntityExecutor(
                static fn (): ConnectionInterface => $c->make(DatabaseManager::class)->connection('tenant'),
            ),
        );
        $this->app->tag([TasksSavedViewEntityExecutor::class], SavedViewsModuleManifest::EXECUTORS_TAG);
    }

    public function boot(): void
    {
        if ($this->app->bound(InMemoryEntityFieldCatalog::class)) {
            $catalog = $this->app->make(InMemoryEntityFieldCatalog::class);
            $catalog->registerEntity(
                EntityTypeKey::fromString('tasks.task'),
                'tasks.tsk_tasks',
                [
                    new EntityFieldDefinition('title', 'title', 'text'),
                    new EntityFieldDefinition('status', 'status', 'text'),
                    new EntityFieldDefinition('priority', 'priority', 'bigint'),
                    new EntityFieldDefinition('due_at', 'due_at', 'timestamptz'),
                    new EntityFieldDefinition('assignee_id', 'assignee_id', 'uuid'),
                    new EntityFieldDefinition('author_id', 'author_id', 'uuid'),
                    new EntityFieldDefinition('department_id', 'department_id', 'uuid'),
                    new EntityFieldDefinition('completed_at', 'completed_at', 'timestamptz'),
                ],
            );
        }

        if ($this->app->bound(SavedViewExecutorRegistry::class) && $this->app->bound(WakeupDispatcher::class)) {
            // Ensure consumer wiring resolves SavedViews platform contracts cleanly
            $this->app->make(SavedViewExecutorRegistry::class);
            $this->app->make(WakeupDispatcher::class);
        }
    }

    public function moduleSlug(): string
    {
        return 'tasks';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-tasks';
    }

    public function ownedSchemas(): array
    {
        return ['tasks'];
    }

    public function operationClasses(): array
    {
        return [];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return TasksCoreServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [self::class];
    }

    public function permissionCatalogContributors(): array
    {
        return [];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }

    public function entityTypes(): array
    {
        return [
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('tasks.task'),
                ownerCell: 'crm',
                qualifiedTable: 'tasks.tsk_tasks',
                displayName: 'Task',
                discussionProfile: new DiscussionProfile(enabled: true),
                driveProfile: new DriveProfile(enabled: true, profileCode: 'task_drive'),
                retentionProfile: new RetentionProfile(supportsLegalHold402Fz: true),
                supportsBoards: true,
                supportsSavedViews: true,
            ),
        ];
    }
}
