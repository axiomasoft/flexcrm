<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter;

use Closure;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\AclReadConnection;
use FlexCrm\Modules\Spreadsheets\Application\Projection\Actions\ReadSheetProjectionAction;
use FlexCrm\Modules\Spreadsheets\Application\Token\SheetEntitlementReader;
use FlexCrm\Modules\Spreadsheets\Application\Token\TariffEntitlementRestriction;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetProjectionReader;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetScope;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandCalculator;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandJournal;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandParser;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetDocumentMutation;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetLockedMutation;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetPermissionFence;
use FlexCrm\Modules\Spreadsheets\Domain\Projection\SheetProjectionRepository;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\CanonicalJson;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\SheetExecutionGateway;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\UniqueIdGenerator;
use FlexCrm\Modules\Spreadsheets\Domain\Token\SheetRoomTokenIssuer;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Exchange\GuardCsvExport;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Exchange\GuardedWorkbookExchangeRuntime;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\PgSheetCommandJournal;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\PgSheetPermissionFence;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetDocumentMutations;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SignedSheetEntitlements;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\VaulterSheetLockedMutation;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\VaulterSheetProjectionRepository;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Schema\SheetTables;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\AuthorizedWorkbookRangeReader;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\DeferWorkbookProjection;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\GuardedWorkbookRuntime;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\OutsideDatabaseTransaction;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\RequireSheetsEntitlement;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\SheetsRealtimeAdmission;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Vaulter\Sheets\Contracts\WorkbookExchangeRuntime;
use Vaulter\Sheets\Contracts\WorkbookRangeReader;
use Vaulter\Sheets\Contracts\WorkbookRuntime;

use Vaulter\Sheets\Contracts\WorkbookRecoveryContext;

final class SpreadsheetsBindings
{
    public static function register(Application $app): void
    {
        $app->scoped(WorkbookRecoveryContext::class, FilesWorkbookRecoveryContext::class);
        $config = $app->make('config');
        $config->set('vaulter.modules.sheets', true);
        $config->set('vaulter.modules.sheets-realtime', true);
        $config->set('vaulter.routes.middleware.authenticated', [
            ...$config->get('vaulter.routes.middleware.authenticated', []),
            RequireSheetsEntitlement::class,
        ]);
        $config->set('vaulter.routes.middleware.hub', [
            SheetsRealtimeAdmission::class,
            ...$config->get('vaulter.routes.middleware.hub', []),
        ]);

        $app->booted(static fn () => DeferWorkbookProjection::register($app, $app->make('events')));
        $app->bind(IdleTransaction::class, OutsideDatabaseTransaction::class);
        $app->bind(SheetExecutionGateway::class, VaulterSheetExecutionGateway::class);
        $app->bind(SheetRoomTokenIssuer::class, VaulterSheetRoomTokenIssuer::class);
        $app->bind(CanonicalJson::class, JcsCanonicalJsonAdapter::class);
        $app->bind(UniqueIdGenerator::class, LaravelUniqueIdGenerator::class);
        $app->bind(SheetCommandParser::class, VaulterWorkbookCommandParser::class);
        $app->bind(SheetCommandCalculator::class, VaulterSheetCommandCalculator::class);
        $app->bind(SheetEntitlementReader::class, SignedSheetEntitlements::class);
        $app->bind(TariffEntitlementRestriction::class, static fn (Application $app): TariffEntitlementRestriction => new TariffEntitlementRestriction(
            $app->make(SheetEntitlementReader::class),
            $app->bound(TariffGatePort::class) ? $app->make(TariffGatePort::class) : null,
        ));
        $app->bind(SheetCommandJournal::class, PgSheetCommandJournal::class);
        $app->bind(SheetDocumentMutation::class, static function (Application $app): SheetDocumentMutation {
            $inner = $app->make(SheetDocumentMutations::class);
            $sqlGuard = $app->make(StateMachineSqlGuard::class);

            return new readonly class($inner, $sqlGuard) implements SheetDocumentMutation
            {
                public function __construct(
                    private SheetDocumentMutations $inner,
                    private StateMachineSqlGuard $sqlGuard,
                ) {}

                public function run(SheetScope $scope, SheetTarget $target, Closure $work): mixed
                {
                    return $this->inner->run(
                        $scope,
                        $target,
                        fn (SheetLockedMutation $locked) => $this->sqlGuard->runGuarded(
                            'vaulter.sheets.commands',
                            ['v_collaboration_commands', 'files.v_sheets_commands'],
                            static fn () => $work($locked),
                            VaulterSheetLockedMutation::connection($locked),
                        ),
                    );
                }
            };
        });
        $app->bind(SheetPermissionFence::class, PgSheetPermissionFence::class);
        $app->when(VaulterSheetProjectionRepository::class)->needs(Closure::class)
            ->give(static fn (Application $app) => $app->make(AclReadConnection::class)->forActor(...));
        $app->bind(SheetProjectionRepository::class, VaulterSheetProjectionRepository::class);
        $app->bind(SheetProjectionReader::class, ReadSheetProjectionAction::class);
        $app->extend(WorkbookRuntime::class, static fn (WorkbookRuntime $runtime, Application $app) => new GuardedWorkbookRuntime(
            $runtime,
            $app->make(OutsideDatabaseTransaction::class),
        ));
        $app->extend(WorkbookExchangeRuntime::class, static fn (WorkbookExchangeRuntime $runtime, Application $app) => new GuardedWorkbookExchangeRuntime(
            $runtime,
            $app->make(OutsideDatabaseTransaction::class),
            $app->make(GuardCsvExport::class),
        ));
        $app->extend(WorkbookRangeReader::class, static fn (WorkbookRangeReader $_, Application $app) => $app->make(
            AuthorizedWorkbookRangeReader::class,
        ));
    }

    public static function boot(TenantSqlGuard $guard, Router $router, Application $app): void
    {
        if (!in_array(config('database.connections.pgsql.username'), ['office_files_migrator', 'office_files_maintenance'], true)) {
            foreach ([...SheetTables::TABLES, SheetTables::PROVISIONS] as $table) {
                $guard->register('pgsql', 'files', $table, 'tenant_id');
            }
        }
        $guard->register('files_acl_replica', 'files', SheetTables::PROVISIONS, 'tenant_id');
        if (!$app->routesAreCached()) {
            SpreadsheetsEndpointCatalog::register($router, $app);
        }
    }
}
