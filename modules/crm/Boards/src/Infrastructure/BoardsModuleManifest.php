<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Infrastructure;

use FlexCrm\Sdk\Access\PermissionScopes;
use Closure;
use DateTimeImmutable;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Boards\Application\Actions\ConfigureBoardColumnsAction;
use FlexCrm\Modules\Boards\Application\Actions\LinkEntityDependencyAction;
use FlexCrm\Modules\Boards\Application\Actions\MoveBoardCardAction;
use FlexCrm\Modules\Boards\Application\Actions\PlanSprintAction;
use FlexCrm\Modules\Boards\Application\Actions\RebalanceColumnWindowAction;
use FlexCrm\Modules\Boards\Application\Queries\GetBoardCardsQuery;
use FlexCrm\Modules\Boards\Application\Queries\ListBoardsQuery;
use FlexCrm\Modules\Boards\Application\Services\BoardAutomationTriggerBridge;
use FlexCrm\Modules\Boards\Application\Services\StageBackedMoveCoordinator;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardAggregatePolicyResolver;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardCardPositionRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardCardVisibility;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardColumnRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\ColumnAggregateCalculator;
use FlexCrm\Modules\Boards\Domain\Contracts\EntityDependencyRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\StageTransitionGateway;
use FlexCrm\Modules\Boards\Domain\Contracts\WorkCalendarReader;
use FlexCrm\Modules\Boards\Domain\Entities\Board;
use FlexCrm\Modules\Boards\Domain\Services\BoardColumnResolver;
use FlexCrm\Modules\Boards\Domain\Services\DependencyCycleGuard;
use FlexCrm\Modules\Boards\Domain\Services\FractionalRankAllocator;
use FlexCrm\Modules\Boards\Infrastructure\Persistence\BoardCardVisibilityAdapter;
use FlexCrm\Modules\Boards\Infrastructure\Persistence\PgBoardCardPositionRepository;
use FlexCrm\Modules\Boards\Infrastructure\Persistence\PgBoardColumnRepository;
use FlexCrm\Modules\Boards\Infrastructure\Persistence\PgBoardRepository;
use FlexCrm\Modules\Boards\Infrastructure\Persistence\PgColumnAggregateQuery;
use FlexCrm\Modules\Boards\Infrastructure\Persistence\PgEntityDependencyRepository;
use FlexCrm\Modules\Boards\Presentation\Http\BoardsEndpointCatalog;
use FlexCrm\Modules\Boards\Presentation\Projection\BoardColumnSummaryProjector;
use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\CellModuleManifest;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class BoardsModuleManifest extends ServiceProvider implements CellModuleManifest, PermissionCatalogContributor
{
    public const string STAGE_GATEWAY_HANDLER_BINDING = 'flexcrm.boards.stage_transition_handler';

    public const string CALENDAR_EXCEPTIONS_BINDING = 'flexcrm.calendar.work_calendar_exceptions';

    public const string AGGREGATE_POLICY_RESOLVER_BINDING = 'flexcrm.boards.aggregate_policy_resolver';

    public const string CARD_VISIBILITY_RESOLVER_BINDING = 'flexcrm.boards.card_visibility_resolver';

    public function __construct(mixed $app = null)
    {
        if ($app instanceof Application) {
            parent::__construct($app);
        }
    }

    public function register(): void
    {
        $dbResolver = static fn (Application $c): Closure => static fn (): ConnectionInterface => $c->make(DatabaseManager::class)->connection('tenant');

        $this->app->singleton(BoardRepository::class, static fn (Application $c): BoardRepository => new PgBoardRepository($dbResolver($c)));
        $this->app->singleton(BoardColumnRepository::class, static fn (Application $c): BoardColumnRepository => new PgBoardColumnRepository($dbResolver($c)));
        $this->app->singleton(BoardCardPositionRepository::class, static fn (Application $c): BoardCardPositionRepository => new PgBoardCardPositionRepository($dbResolver($c)));
        $this->app->singleton(BoardCardVisibility::class, static function (Application $c) use ($dbResolver): BoardCardVisibility {
            $bound = $c->bound(self::CARD_VISIBILITY_RESOLVER_BINDING) ? $c->make(self::CARD_VISIBILITY_RESOLVER_BINDING) : null;
            if ($bound instanceof BoardCardVisibility) {
                return $bound;
            }

            return new BoardCardVisibilityAdapter(
                db: $dbResolver($c),
                customFilter: $bound instanceof Closure ? $bound : null,
            );
        });
        $this->app->singleton(EntityDependencyRepository::class, static fn (Application $c): EntityDependencyRepository => new PgEntityDependencyRepository($dbResolver($c)));
        $this->app->singleton(ColumnAggregateCalculator::class, static fn (Application $c): ColumnAggregateCalculator => new PgColumnAggregateQuery(
            db: static fn (): ?ConnectionInterface => $c->bound(DatabaseManager::class) ? $c->make(DatabaseManager::class)->connection('tenant') : null,
        ));

        $this->app->singleton(BoardAggregatePolicyResolver::class, static function (Application $c): BoardAggregatePolicyResolver {
            $bound = $c->bound(self::AGGREGATE_POLICY_RESOLVER_BINDING) ? $c->make(self::AGGREGATE_POLICY_RESOLVER_BINDING) : null;
            if ($bound instanceof BoardAggregatePolicyResolver) {
                return $bound;
            }
            $resolver = $bound instanceof Closure ? $bound : null;

            return new class($resolver) implements BoardAggregatePolicyResolver {
                /**
                 * @param (Closure(Board, OperationContext): array{canReadField: bool, preventAggInference: bool})|null $resolver
                 */
                public function __construct(
                    private readonly ?Closure $resolver = null,
                ) {}

                public function resolveAggregatePolicy(Board $board, OperationContext $ctx): array
                {
                    if ($this->resolver === null) {
                        return [
                            'canReadField' => false,
                            'preventAggInference' => true,
                        ];
                    }

                    /** @var array{canReadField: bool, preventAggInference: bool} */
                    return ($this->resolver)($board, $ctx);
                }
            };
        });

        $this->app->singleton(WorkCalendarReader::class, static function (Application $c): WorkCalendarReader {
            $sdkReaderContract = 'FlexCrm\\Sdk\\Constructor\\WorkCalendarReader';
            if ($c->bound($sdkReaderContract)) {
                $sdkReader = $c->make($sdkReaderContract);
                if (is_object($sdkReader)) {
                    $addCallable = [$sdkReader, 'addWorkMinutes'];
                    $isWorkingCallable = [$sdkReader, 'isWorkingDay'];
                    if (is_callable($addCallable) && is_callable($isWorkingCallable)) {
                        return new class(
                            Closure::fromCallable($addCallable),
                            Closure::fromCallable($isWorkingCallable),
                        ) implements WorkCalendarReader {
                            /**
                             * @param Closure(DateTimeImmutable, int, string): DateTimeImmutable $addWorkMinutesFn
                             * @param Closure(DateTimeImmutable, string): bool $isWorkingDayFn
                             */
                            public function __construct(
                                private readonly Closure $addWorkMinutesFn,
                                private readonly Closure $isWorkingDayFn,
                            ) {}

                            public function addWorkMinutes(DateTimeImmutable $anchor, int $workMinutes, string $companyId): DateTimeImmutable
                            {
                                return ($this->addWorkMinutesFn)($anchor, $workMinutes, $companyId);
                            }

                            public function isWorkingDay(DateTimeImmutable $date, string $companyId): bool
                            {
                                return (bool) ($this->isWorkingDayFn)($date, $companyId);
                            }
                        };
                    }
                }
            }

            $exceptionsLookup = $c->bound(self::CALENDAR_EXCEPTIONS_BINDING) ? $c->make(self::CALENDAR_EXCEPTIONS_BINDING) : null;

            return new class($exceptionsLookup instanceof Closure ? $exceptionsLookup : null) implements WorkCalendarReader {
                /**
                 * @param (Closure(string, string): ?bool)|null $exceptionIsWorkingDay `fn(string $companyId, string $ymd): ?bool`
                 */
                public function __construct(
                    private readonly ?Closure $exceptionIsWorkingDay = null,
                ) {}

                public function addWorkMinutes(DateTimeImmutable $anchor, int $workMinutes, string $companyId): DateTimeImmutable
                {
                    if ($workMinutes === 0) {
                        return $anchor;
                    }

                    $workdayMinutes = 480; // Standard 8h workday (480 min)
                    $direction = $workMinutes > 0 ? 1 : -1;
                    $remaining = abs($workMinutes);
                    $cursor = $anchor;

                    $wholeDays = intdiv($remaining, $workdayMinutes);
                    $extraMinutes = $remaining % $workdayMinutes;

                    while ($wholeDays > 0) {
                        $cursor = $cursor->modify(($direction > 0 ? '+1' : '-1').' day');
                        if ($this->isWorkingDay($cursor, $companyId)) {
                            --$wholeDays;
                        }
                    }

                    if ($extraMinutes > 0) {
                        $cursor = $cursor->modify(($direction > 0 ? '+' : '-').$extraMinutes.' minutes');
                        while (! $this->isWorkingDay($cursor, $companyId)) {
                            $cursor = $cursor->modify(($direction > 0 ? '+1' : '-1').' day');
                        }
                    }

                    return $cursor;
                }

                public function isWorkingDay(DateTimeImmutable $date, string $companyId): bool
                {
                    if ($this->exceptionIsWorkingDay !== null) {
                        $override = ($this->exceptionIsWorkingDay)($companyId, $date->format('Y-m-d'));
                        if (is_bool($override)) {
                            return $override;
                        }
                    }

                    $isoDayOfWeek = (int) $date->format('N');

                    return $isoDayOfWeek >= 1 && $isoDayOfWeek <= 5;
                }
            };
        });

        $this->app->singleton(StageTransitionGateway::class, static function (Application $c): StageTransitionGateway {
            $handler = $c->bound(self::STAGE_GATEWAY_HANDLER_BINDING) ? $c->make(self::STAGE_GATEWAY_HANDLER_BINDING) : null;

            return new class($handler instanceof Closure ? $handler : null) implements StageTransitionGateway {
                /**
                 * @param (Closure(string, string, ?string, string, OperationContext): void)|null $handler
                 */
                public function __construct(
                    private readonly ?Closure $handler = null,
                ) {}

                public function transitionStage(
                    string $entityType,
                    string $entityId,
                    ?string $fromStageId,
                    string $toStageId,
                    OperationContext $ctx,
                ): void {
                    if ($this->handler === null) {
                        throw new DomainProblem(
                            ProblemCategory::Unavailable,
                            'boards.stage_gateway_unavailable',
                            sprintf('No stage transition gateway registered for entityType "%s".', $entityType),
                        );
                    }

                    ($this->handler)($entityType, $entityId, $fromStageId, $toStageId, $ctx);
                }
            };
        });

        $this->app->singleton(FractionalRankAllocator::class);
        $this->app->singleton(BoardColumnResolver::class);
        $this->app->singleton(BoardColumnSummaryProjector::class);
        $this->app->singleton(DependencyCycleGuard::class);
        $this->app->singleton(StageBackedMoveCoordinator::class);
        $this->app->singleton(BoardAutomationTriggerBridge::class);

        $this->app->singleton(RebalanceColumnWindowAction::class);
        $this->app->singleton(ConfigureBoardColumnsAction::class);
        $this->app->singleton(MoveBoardCardAction::class);
        $this->app->singleton(PlanSprintAction::class);
        $this->app->singleton(LinkEntityDependencyAction::class);
        $this->app->singleton(ListBoardsQuery::class);
        $this->app->singleton(GetBoardCardsQuery::class);
    }

    public function boot(): void
    {
        if ($this->app->bound(Router::class)) {
            BoardsEndpointCatalog::register($this->app->make(Router::class), $this->app);
        }
    }

    public function moduleSlug(): string
    {
        return 'boards';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-boards';
    }

    public function ownedSchemas(): array
    {
        return ['boards'];
    }

    public function operationClasses(): array
    {
        return [
            ListBoardsQuery::class,
            GetBoardCardsQuery::class,
            ConfigureBoardColumnsAction::class,
            MoveBoardCardAction::class,
            PlanSprintAction::class,
            LinkEntityDependencyAction::class,
            RebalanceColumnWindowAction::class,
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
                key: 'boards.board.view',
                domain: 'boards',
                title: 'View boards and cards',
                description: 'Allows listing boards and reading ordered columns, cards, and FLS-redacted totals.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'boards.board.configure',
                domain: 'boards',
                title: 'Configure board columns and WIP limits',
                description: 'Allows configuring board columns, WIP limits, stage bindings, and auto_mutations.',
                supportedScopes: PermissionScopes::WORKSPACE,
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'boards.card.move',
                domain: 'boards',
                title: 'Move board cards and manage dependencies',
                description: 'Allows moving cards across/within columns and linking FS/SS/FF/SF dependencies.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'boards.sprint.plan',
                domain: 'boards',
                title: 'Plan Scrum sprints',
                description: 'Allows planning sprints by assigning backlog items to sprint columns.',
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
