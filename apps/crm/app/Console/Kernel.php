<?php

declare(strict_types=1);

namespace App\Console;

use App\Operations\CrmOperationIntentDispatcher;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Outbox\DirtySet\ReconciliationSweeper;
use FlexChassis\Outbox\Schema\PartitionMaintainer;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Tasks\Application\Wakeup\Services\WakeupDispatcher;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\WakeupTenantSelection;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;

final class Kernel extends ConsoleKernel
{
    public const string LOCK_STORE = 'central';

    protected function schedule(Schedule $schedule): void
    {
        self::registerSchedule($schedule, $this->app);
    }

    public static function registerSchedule(Schedule $schedule, ?Container $container = null): void
    {
        if (method_exists(Schedule::class, 'alwaysOnOneServer')) {
            Schedule::alwaysOnOneServer();
        }
        $schedule->useCache(self::LOCK_STORE);

        $schedule->call(static function () use ($container): void {
            if ($container?->bound(CrmOperationIntentDispatcher::class)) {
                $_ = $container->make(CrmOperationIntentDispatcher::class)->monitor();
            }
        })->name('crm:operations:monitor')->everyMinute()->onOneServer()->withoutOverlapping(5);

        $account = (string) getenv('FLEXCRM_WORKER_ACCOUNT_ID');
        $company = (string) getenv('FLEXCRM_WORKER_COMPANY_ID');
        // Laravel callback mutexes hash the description. Distinct scopes must never share a lock.
        $suffix = $account === '' && $company === '' ? '' : ':'.hash('sha256', $account.'/'.$company);
        $schedule->call(static function () use ($container, $account, $company): void {
            if ($account !== '' && $company !== '' && $container?->bound(CrmOperationIntentDispatcher::class)) {
                $_ = $container->make(CrmOperationIntentDispatcher::class)->dispatch($account, $company);
            }
        })->name('crm:operations:dispatch'.$suffix)->everyMinute()->onOneServer()->withoutOverlapping(5);

        $schedule->call(static function () use ($container): void {
            if ($container === null
                || !$container->bound(WakeupDispatcher::class)
                || !$container->bound(DatabaseManager::class)
                || !$container->bound(OrgTransaction::class)
                || !$container->bound(TenantRuntime::class)
                || !$container->bound(WakeupTenantSelection::class)) {
                return;
            }
            $account = (string) (getenv('FLEXCRM_WORKER_ACCOUNT_ID') ?: '');
            $company = (string) (getenv('FLEXCRM_WORKER_COMPANY_ID') ?: '');
            $actor = (string) (getenv('FLEXCRM_WORKER_ACTOR_ID') ?: '');
            $role = (string) (getenv('FLEXCRM_WORKER_ROLE_ID') ?: '');
            $roleSlug = (string) (getenv('FLEXCRM_WORKER_ROLE_SLUG') ?: '');
            if ($account === '' || $company === '' || $actor === '' || $role === '' || $roleSlug === '') {
                return;
            }
            $selection = $container->make(WakeupTenantSelection::class)->resolve($account, [
                'companyId' => $company,
                'companyMode' => ScopeMode::Scoped->value,
                'actorId' => $actor,
                'activeRoleId' => $role,
                'activeRoleSlug' => $roleSlug,
                'orgEpoch' => '0',
            ]);
            $transactions = $container->make(OrgTransaction::class);
            $database = $container->make(DatabaseManager::class);
            $dispatcher = $container->make(WakeupDispatcher::class);
            $_ = $container->make(TenantRuntime::class)->run(
                $selection,
                new Purpose('tenant:queue'),
                static function () use ($database, $transactions, $dispatcher): array {
                    $scope = $transactions->run(static fn (): ScopeContext => $transactions->scope());

                    return $dispatcher->dispatch($database->connection('tenant'), $scope, (string) gethostname(), 20, 60);
                },
            );
        })->name('crm:tasks:wakeups-dispatch')->everyMinute()->onOneServer()->withoutOverlapping(5);

        $schedule->call(static function () use ($container): void {
            if ($container === null
                || !$container->bound(PartitionMaintainer::class)
                || !$container->bound(DatabaseManager::class)) {
                return;
            }
            $database = $container->make(DatabaseManager::class);
            $connName = ($container->bound('config') && is_array($container->make('config')->get('database.connections.pgsql_direct')))
                ? 'pgsql_direct'
                : 'pgsql';
            $_ = $container->make(PartitionMaintainer::class)->ensureDailyPartitions(
                $database->connection($connName),
                new DateTimeImmutable('now', new DateTimeZone('UTC')),
            );
        })->name('crm:partitions:ensure')->daily()->onOneServer()->withoutOverlapping(60);

        $schedule->call(static function () use ($container): void {
            if ($container !== null && $container->bound(ReconciliationSweeper::class)) {
                $_ = $container->make(ReconciliationSweeper::class)->sweepOnce();
            }
        })->name('crm:outbox:reconcile')->everyMinute()->onOneServer()->withoutOverlapping(5);
    }
}
