<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure;

use Closure;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\Projects\Application\Actions\BindProjectDepartmentAction;
use FlexCrm\Modules\Projects\Application\Actions\CreateProjectFromTemplateAction;
use FlexCrm\Modules\Projects\Application\Actions\LinkEntityToProjectAction;
use FlexCrm\Modules\Projects\Application\Actions\ManageProjectMembersAction;
use FlexCrm\Modules\Projects\Application\Actions\TransitionProjectStatusAction;
use FlexCrm\Modules\Projects\Application\Actions\UpdateProjectAction;
use FlexCrm\Modules\Projects\Application\Queries\GetProjectQuery;
use FlexCrm\Modules\Projects\Application\Queries\ListProjectsQuery;
use FlexCrm\Modules\Projects\Application\Services\AclEpochDeltaPublisher;
use FlexCrm\Modules\Projects\Application\Services\ProjectProvisioningOrchestrator;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectAssignedEntityReader;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectDepartmentBindingRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectEntityLinkRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectMemberRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectWorkspaceProvisioner;
use FlexCrm\Modules\Projects\Domain\Entities\Project;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectEntityLink;
use FlexCrm\Modules\Projects\Domain\Services\ProjectAccessEvaluator;
use FlexCrm\Modules\Projects\Infrastructure\Outbox\ProjectOutboxWorker;
use FlexCrm\Modules\Projects\Infrastructure\Persistence\PgProjectDepartmentBindingRepository;
use FlexCrm\Modules\Projects\Infrastructure\Persistence\PgProjectEntityLinkRepository;
use FlexCrm\Modules\Projects\Infrastructure\Persistence\PgProjectMemberRepository;
use FlexCrm\Modules\Projects\Infrastructure\Persistence\PgProjectRepository;
use FlexCrm\Modules\Projects\Infrastructure\Wire\WireDriveProvisioningClient;
use FlexCrm\Modules\Projects\Infrastructure\Wire\WireFeedProvisioningClient;
use FlexCrm\Modules\Projects\Infrastructure\Wire\WireMessengerProvisioningClient;
use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use FlexCrm\Sdk\Entity\EntityTypeContributor;
use FlexCrm\Sdk\Entity\EntityTypeDescriptor;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Entity\RetentionProfile;
use FlexCrm\Sdk\ModuleManifest;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class ProjectsModuleManifest extends ServiceProvider implements ModuleManifest, PermissionCatalogContributor, EntityTypeContributor
{
    public const string ASSIGNED_ENTITY_READER_BINDING = 'flexcrm.projects.assigned_entity_reader';

    public function __construct(mixed $app = null)
    {
        if ($app instanceof Application) {
            parent::__construct($app);
        }
    }

    public function register(): void
    {
        $dbResolver = static fn (Application $c): Closure => static fn (): ConnectionInterface => $c->make(DatabaseManager::class)->connection('tenant');

        $this->app->singleton(ProjectRepository::class, static fn (Application $c): ProjectRepository => new PgProjectRepository($dbResolver($c)));
        $this->app->singleton(ProjectMemberRepository::class, static fn (Application $c): ProjectMemberRepository => new PgProjectMemberRepository($dbResolver($c)));
        $this->app->singleton(ProjectDepartmentBindingRepository::class, static fn (Application $c): ProjectDepartmentBindingRepository => new PgProjectDepartmentBindingRepository($dbResolver($c)));
        $this->app->singleton(ProjectEntityLinkRepository::class, static fn (Application $c): ProjectEntityLinkRepository => new PgProjectEntityLinkRepository($dbResolver($c)));
        $this->app->singleton(ProjectAccessEvaluator::class);
        $this->app->singleton(ProjectAssignedEntityReader::class, static function (Application $c): ProjectAssignedEntityReader {
            $bound = $c->bound(self::ASSIGNED_ENTITY_READER_BINDING) ? $c->make(self::ASSIGNED_ENTITY_READER_BINDING) : null;
            if ($bound instanceof ProjectAssignedEntityReader) {
                return $bound;
            }
            $resolver = $bound instanceof Closure ? $bound : null;

            return new class($resolver) implements ProjectAssignedEntityReader {
                /**
                 * @param (Closure(Project, OperationContext, list<ProjectEntityLink>): list<string>)|null $resolver
                 */
                public function __construct(
                    private readonly ?Closure $resolver = null,
                ) {}

                public function listAssignedOrFollowedEntityKeys(
                    Project $project,
                    OperationContext $ctx,
                    array $links,
                ): array {
                    if ($this->resolver === null) {
                        return [];
                    }

                    /** @var list<string> */
                    return ($this->resolver)($project, $ctx, $links);
                }
            };
        });

        $this->app->singleton(WireDriveProvisioningClient::class, static fn (Application $c): WireDriveProvisioningClient => new WireDriveProvisioningClient(
            wire: $c->make(WireClient::class),
            dbGuard: static fn (): ?ConnectionInterface => $c->bound(DatabaseManager::class) ? $c->make(DatabaseManager::class)->connection('tenant') : null,
        ));
        $this->app->singleton(WireMessengerProvisioningClient::class, static fn (Application $c): WireMessengerProvisioningClient => new WireMessengerProvisioningClient(
            wire: $c->make(WireClient::class),
            dbGuard: static fn (): ?ConnectionInterface => $c->bound(DatabaseManager::class) ? $c->make(DatabaseManager::class)->connection('tenant') : null,
        ));
        $this->app->singleton(WireFeedProvisioningClient::class, static fn (Application $c): WireFeedProvisioningClient => new WireFeedProvisioningClient(
            wire: $c->make(WireClient::class),
            dbGuard: static fn (): ?ConnectionInterface => $c->bound(DatabaseManager::class) ? $c->make(DatabaseManager::class)->connection('tenant') : null,
        ));

        $this->app->singleton(ProjectWorkspaceProvisioner::class, static function (Application $c): ProjectWorkspaceProvisioner {
            return new class(
                $c->make(WireDriveProvisioningClient::class),
                $c->make(WireMessengerProvisioningClient::class),
                $c->make(WireFeedProvisioningClient::class),
            ) implements ProjectWorkspaceProvisioner {
                public function __construct(
                    private readonly WireDriveProvisioningClient $drive,
                    private readonly WireMessengerProvisioningClient $messenger,
                    private readonly WireFeedProvisioningClient $feed,
                ) {}

                public function ensureEntityDrive(
                    Project $project,
                    string $accountId,
                    string $actorUserId,
                    string $operationId,
                    string $idempotencyKey,
                    int $remainingBudgetMs,
                    array $seedFolders = [],
                    array $principalGroupUrns = [],
                    ?string $traceparent = null,
                ): array {
                    return $this->drive->ensureEntityDrive(
                        project: $project,
                        accountId: $accountId,
                        actorUserId: $actorUserId,
                        operationId: $operationId,
                        idempotencyKey: $idempotencyKey,
                        budget: $this->startBudget($remainingBudgetMs),
                        seedFolders: $seedFolders,
                        principalGroupUrns: $principalGroupUrns,
                        traceparent: $traceparent,
                    );
                }

                public function ensureProjectSpace(
                    Project $project,
                    string $accountId,
                    string $actorUserId,
                    string $operationId,
                    string $idempotencyKey,
                    int $remainingBudgetMs,
                    array $memberUserIds = [],
                    array $principalGroupUrns = [],
                    ?string $traceparent = null,
                ): array {
                    return $this->messenger->ensureProjectSpace(
                        project: $project,
                        accountId: $accountId,
                        actorUserId: $actorUserId,
                        operationId: $operationId,
                        idempotencyKey: $idempotencyKey,
                        budget: $this->startBudget($remainingBudgetMs),
                        memberUserIds: $memberUserIds,
                        principalGroupUrns: $principalGroupUrns,
                        traceparent: $traceparent,
                    );
                }

                public function ensureProjectFeedGroup(
                    Project $project,
                    string $accountId,
                    string $actorUserId,
                    string $operationId,
                    string $idempotencyKey,
                    int $remainingBudgetMs,
                    array $initialMemberIds = [],
                    array $principalGroupUrns = [],
                    ?string $traceparent = null,
                ): array {
                    return $this->feed->ensureProjectFeedGroup(
                        project: $project,
                        accountId: $accountId,
                        actorUserId: $actorUserId,
                        operationId: $operationId,
                        idempotencyKey: $idempotencyKey,
                        budget: $this->startBudget($remainingBudgetMs),
                        initialMemberIds: $initialMemberIds,
                        principalGroupUrns: $principalGroupUrns,
                        traceparent: $traceparent,
                    );
                }

                private function startBudget(int $remainingBudgetMs): WireDeadlineBudget
                {
                    return WireDeadlineBudget::start(min(WireDeadlineBudget::MAX_MS, max(0, $remainingBudgetMs)));
                }
            };
        });

        $this->app->singleton(AclEpochDeltaPublisher::class, static function (Application $c): AclEpochDeltaPublisher {
            return new AclEpochDeltaPublisher(
                redisPublish: static function (string $channel, string $canonicalPayload) use ($c): void {
                    $conn = $c->bound(DatabaseManager::class)
                        ? $c->make(DatabaseManager::class)->connection('tenant')
                        : null;
                    if ($conn instanceof ConnectionInterface) {
                        ExternalIoGuard::assertOutsideTransaction($conn, AclEpochDeltaPublisher::REDIS_CHANNEL);
                    }
                    if ($c->bound('redis')) {
                        $c->make('redis')->connection('tenant')->publish($channel, $canonicalPayload);
                    }
                },
                afterCommitScheduler: static function (Closure $work, Closure $defer) use ($c): void {
                    $conn = $c->bound(DatabaseManager::class)
                        ? $c->make(DatabaseManager::class)->connection('tenant')
                        : null;
                    if (! ($conn instanceof ConnectionInterface) || ! TransactionState::isOpen($conn)) {
                        $work();

                        return;
                    }
                    if (method_exists($conn, 'afterCommit')) {
                        $probe = new class {
                            public bool $deferredToManager = true;
                        };
                        try {
                            $conn->afterCommit(static function () use ($conn, $work, $probe): void {
                                if (TransactionState::isOpen($conn)) {
                                    $probe->deferredToManager = false;

                                    return;
                                }
                                $work();
                            });
                            if ($probe->deferredToManager) {
                                return;
                            }
                        } catch (RuntimeException) {
                            // Fall back to explicit deferred queue when TransactionsManager is absent.
                        }
                    }
                    $defer($work);
                },
            );
        });

        $this->app->singleton(ProjectProvisioningOrchestrator::class);
        $this->app->singleton(ProjectOutboxWorker::class);

        $this->app->singleton(CreateProjectFromTemplateAction::class);
        $this->app->singleton(UpdateProjectAction::class);
        $this->app->singleton(ManageProjectMembersAction::class);
        $this->app->singleton(BindProjectDepartmentAction::class);
        $this->app->singleton(LinkEntityToProjectAction::class);
        $this->app->singleton(TransitionProjectStatusAction::class);
        $this->app->singleton(ListProjectsQuery::class);
        $this->app->singleton(GetProjectQuery::class);
    }

    public function moduleSlug(): string
    {
        return 'projects';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-projects';
    }

    public function ownedSchemas(): array
    {
        return ['projects'];
    }

    public function operationClasses(): array
    {
        return [
            ListProjectsQuery::class,
            GetProjectQuery::class,
            CreateProjectFromTemplateAction::class,
            UpdateProjectAction::class,
            ManageProjectMembersAction::class,
            BindProjectDepartmentAction::class,
            LinkEntityToProjectAction::class,
            TransitionProjectStatusAction::class,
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
        return [self::class];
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
                key: 'projects.project.view',
                domain: 'projects',
                title: 'View project workspaces',
                description: 'Allows reading visible project workspaces, spaces, and filtered entity links.',
            ),
            new PermissionDefinition(
                key: 'projects.project.create',
                domain: 'projects',
                title: 'Create project workspaces',
                description: 'Allows creating project collaboration workspaces from templates.',
            ),
            new PermissionDefinition(
                key: 'projects.project.edit',
                domain: 'projects',
                title: 'Edit project workspaces',
                description: 'Allows updating project metadata, status transitions, and entity links.',
            ),
            new PermissionDefinition(
                key: 'projects.member.manage',
                domain: 'projects',
                title: 'Manage project members and department bindings',
                description: 'Allows adding/removing members and binding departments with Principal-Group URN sync.',
                sensitive: true,
            ),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [];
    }

    public function entityTypes(): array
    {
        return [
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('projects.project'),
                ownerCell: 'crm',
                qualifiedTable: 'projects.projects',
                displayName: 'Project',
                discussionProfile: new DiscussionProfile(enabled: true, autoCreateChannel: true),
                driveProfile: new DriveProfile(
                    enabled: true,
                    profileCode: 'project_drive',
                    defaultSubfolders: ProjectProvisioningOrchestrator::DEFAULT_DRIVE_SEED_FOLDERS,
                    usesPrincipalGroupUrn: true,
                ),
                retentionProfile: new RetentionProfile(
                    defaultLegalBasis: '152fz_art21',
                    supportsLegalHold402Fz: true,
                ),
                supportsBoards: true,
                supportsSavedViews: true,
            ),
        ];
    }
}
