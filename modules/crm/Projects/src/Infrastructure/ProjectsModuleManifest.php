<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure;

use FlexCrm\Sdk\Access\PermissionScopes;
use Closure;
use Flex\Kernel\Database\ExternalIoGuard;
use Flex\Kernel\Database\TransactionState;
use FlexCrm\Modules\Projects\Infrastructure\Repositories\ProjectWorkspaceRepository;
use FlexCrm\Modules\Projects\Infrastructure\Wire\ProjectsWireAdmission;
use FlexCrm\Modules\Projects\Application\Actions\ChangeProjectMembershipAction;
use Flex\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\Projects\Application\Actions\BindProjectDepartmentAction;
use FlexCrm\Modules\Projects\Application\Actions\CreateProjectFromTemplateAction;
use FlexCrm\Modules\Projects\Application\Actions\LinkEntityToProjectAction;
use FlexCrm\Modules\Projects\Application\Actions\ManageProjectMembersAction;
use FlexCrm\Modules\Projects\Application\Actions\ProjectWorkspaceAction;
use FlexCrm\Modules\Projects\Application\Actions\TransitionProjectStatusAction;
use FlexCrm\Modules\Projects\Application\Actions\UpdateProjectAction;
use FlexCrm\Modules\Projects\Application\Queries\GetProjectQuery;
use FlexCrm\Modules\Projects\Application\Queries\ListProjectsQuery;
use FlexCrm\Modules\Projects\Application\Queries\ReadProjectCalendarWindowQuery;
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
use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Access\PermissionDefinition;
use Flex\Sdk\Access\RolePresetGrant;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use Flex\Sdk\Entity\EntityTypeContributor;
use Flex\Sdk\Entity\EntityTypeDescriptor;
use Flex\Sdk\Entity\EntityTypeKey;
use Flex\Sdk\Entity\RetentionProfile;
use FlexCrm\Sdk\CellModuleManifest;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class ProjectsModuleManifest extends ServiceProvider implements CellModuleManifest, PermissionCatalogContributor, EntityTypeContributor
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

        $this->app->singleton(PgProjectRepository::class, static fn (Application $c) => new PgProjectRepository($dbResolver($c)));
        $this->app->alias(PgProjectRepository::class, ProjectRepository::class);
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
            wire: $c->make(ProjectsWireAdmission::CLIENT),
            contextFactory: $c->make(ProjectsWireAdmission::class)->outgoing(...),
            dbGuard: static fn (): ?ConnectionInterface => $c->bound(DatabaseManager::class) ? $c->make(DatabaseManager::class)->connection('tenant') : null,
        ));
        $this->app->singleton(WireMessengerProvisioningClient::class, static fn (Application $c): WireMessengerProvisioningClient => new WireMessengerProvisioningClient(
            wire: $c->make(ProjectsWireAdmission::CLIENT),
            contextFactory: $c->make(ProjectsWireAdmission::class)->outgoing(...),
            dbGuard: static fn (): ?ConnectionInterface => $c->bound(DatabaseManager::class) ? $c->make(DatabaseManager::class)->connection('tenant') : null,
        ));
        $this->app->singleton(WireFeedProvisioningClient::class, static fn (Application $c): WireFeedProvisioningClient => new WireFeedProvisioningClient(
            wire: $c->make(ProjectsWireAdmission::CLIENT),
            contextFactory: $c->make(ProjectsWireAdmission::class)->outgoing(...),
            dbGuard: static fn (): ?ConnectionInterface => $c->bound(DatabaseManager::class) ? $c->make(DatabaseManager::class)->connection('tenant') : null,
        ));

        $this->app->bind(ProjectWorkspaceProvisioner::class, static function (Application $c, array $parameters): ProjectWorkspaceProvisioner {
            return new class(
                $c->make(WireDriveProvisioningClient::class),
                $c->make(WireMessengerProvisioningClient::class),
                $c->make(WireFeedProvisioningClient::class),
                $parameters['lease'] ?? null,
            ) implements ProjectWorkspaceProvisioner {
                public function __construct(
                    private readonly WireDriveProvisioningClient $drive,
                    private readonly WireMessengerProvisioningClient $messenger,
                    private readonly WireFeedProvisioningClient $feed,
                    private readonly ?object $lease,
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
                        lease: $this->lease,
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
                        lease: $this->lease,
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
                        lease: $this->lease,
                    );
                }

                private function startBudget(int $remainingBudgetMs): WireDeadlineBudget
                {
                    return WireDeadlineBudget::start(min(WireDeadlineBudget::MAX_MS, max(0, $remainingBudgetMs)));
                }
            };
        });

        $this->app->singleton(AclEpochDeltaPublisher::class, static function (Application $c): AclEpochDeltaPublisher {
            $redis = static function () use ($c): object {
                $db = $c->make(DatabaseManager::class)->connection('tenant');
                ExternalIoGuard::assertOutsideTransaction($db, AclEpochDeltaPublisher::REDIS_CHANNEL);
                $connection = $c['config']->get('cache.stores.tenant.connection');
                if (!is_string($connection) || $connection === '' || !$c['config']->has('database.redis.'.$connection)) {
                    throw new \RuntimeException('Redis tenant cache is unavailable.');
                }

                return $c->make('redis')->connection($connection);
            };

            return new AclEpochDeltaPublisher(
                redisConnection: $redis,
                redisPublish: static function (string $channel, string $canonicalPayload) use ($redis): void {
                    $redis()->publish($channel, $canonicalPayload);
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

        $this->app->bind(ProjectProvisioningOrchestrator::class, static fn (Application $c) => new ProjectProvisioningOrchestrator(
            $c->make(ProjectWorkspaceProvisioner::class), $c->make(ProjectRepository::class),
            forLease: static fn (object $lease): ProjectWorkspaceProvisioner =>
                $c->make(ProjectWorkspaceProvisioner::class, ['lease' => $lease]),
        ));
        $this->app->bind(ProjectWorkspaceRepository::class);
        $this->app->bind(ProjectsWireAdmission::class);
        $this->app->bind(ProjectOutboxWorker::class);

        $this->app->singleton(CreateProjectFromTemplateAction::class);
        $this->app->singleton(UpdateProjectAction::class);
        $this->app->bind(ProjectWorkspaceAction::class);
        $this->app->bind(ManageProjectMembersAction::class);
        $this->app->singleton(BindProjectDepartmentAction::class);
        $this->app->singleton(LinkEntityToProjectAction::class);
        $this->app->singleton(TransitionProjectStatusAction::class);
        $this->app->singleton(ListProjectsQuery::class);
        $this->app->singleton(GetProjectQuery::class);
        $this->app->singleton(ReadProjectCalendarWindowQuery::class);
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
            ChangeProjectMembershipAction::class,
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
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'projects.project.create',
                domain: 'projects',
                title: 'Create project workspaces',
                description: 'Allows creating project collaboration workspaces from templates.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'projects.project.edit',
                domain: 'projects',
                title: 'Edit project workspaces',
                description: 'Allows updating project metadata, status transitions, and entity links.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'projects.member.manage',
                domain: 'projects',
                title: 'Manage project members and department bindings',
                description: 'Allows adding/removing members and binding departments with Principal-Group URN sync.',
                supportedScopes: PermissionScopes::WORKSPACE,
                sensitive: true,
            ),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [new RolePresetGrant('system_account_owner', ['projects.member.manage'])];
    }

    private static function membershipFields(): array
    {
        return array_fill_keys(['memberRefs', 'memberRefs.userId', 'memberRefs.role', 'user_id', 'role', 'action'], ['mode' => 'read_write'])
            + array_fill_keys(['version', 'acl_epoch'], ['mode' => 'read_only']);
    }

    public function permissionMetadata(): array
    {
        return [
            'projects.member.manage' => ['fls_fields' => array_keys(self::membershipFields())],
            'projects.project.view' => ['fls_fields' => ReadProjectCalendarWindowQuery::FIELDS],
        ];
    }

    public function presetMetadata(): array
    {
        return ['system_account_owner' => ['grants' => ['projects.member.manage' => [
            'data_scope' => 'company', 'field_policy' => ['default_mode' => 'hidden', 'fields' => self::membershipFields()],
        ]]]];
    }

    public function entityTypes(): array
    {
        return [
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('projects.project'),
                ownerApp: 'crm',
                qualifiedTable: 'projects.projects',
                displayName: 'Project',
                retentionProfile: new RetentionProfile(
                    defaultLegalBasis: '152fz_art21',
                    supportsLegalHold: true,
                ),
                supportsBoards: true,
                supportsSavedViews: true,
                extensions: [
                    'discussionProfile' => new DiscussionProfile(enabled: true, autoCreateChannel: true),
                    'driveProfile' => new DriveProfile(
                    enabled: true,
                    profileCode: 'crm_entity',
                    defaultSubfolders: ProjectProvisioningOrchestrator::DEFAULT_DRIVE_SEED_FOLDERS,
                    usesPrincipalGroupUrn: true,
                ),
                ],
            ),
        ];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
