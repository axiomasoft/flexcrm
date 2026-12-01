<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Tasks\Application\Kpi\Services\TaskPerformanceProjector;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\TimeLog\Actions\StartTimerAction;
use FlexCrm\Modules\Tasks\Application\TimeLog\Services\TimerService;
use FlexCrm\Modules\Tasks\Infrastructure\Outbox\OutboxTaskEventPublisher;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgPerformanceRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgTaskRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgTimerRepository;
use Illuminate\Database\PostgresConnection;
use PDO;

require_once __DIR__.'/WakeupAndSavedViewsPostgresTestCase.php';

abstract class TasksCorePostgresTestCase extends WakeupAndSavedViewsPostgresTestCase
{
    /** @param array<string, mixed> $input */
    protected function seedTask(string $assignee, array $input = []): string
    {
        return $this->tenantTx($this->runtime, fn (PostgresConnection $db): string => $db->table('tasks.tsk_tasks')
            ->insertGetId($input + ['company_id' => $this->company, 'author_id' => $this->actor, 'assignee_id' => $assignee, 'title' => 'Task']));
    }

    /** @return array{ScopedDatabasePort, AccessPipelinePort, TaskAccess, PgTaskRepository, TaskPerformanceProjector, OutboxTaskEventPublisher} */
    protected function services(string $actor, ?PostgresConnection $connection = null, bool $canAccept = false, string $roleSlug = 'owner'): array
    {
        $connection ??= $this->runtime;
        $db = $this->createStub(ScopedDatabasePort::class);
        $db->method('run')->willReturnCallback(fn (callable $work) => $this->tenantTx($connection, $work, actor: $actor));
        $db->method('isActive')->willReturnCallback(fn (): bool => $connection->transactionLevel() > 0);
        $db->method('scope')->willReturnCallback(function () use ($actor, $connection, $roleSlug): ScopeContext {
            self::assertGreaterThan(0, $connection->transactionLevel());
            $base = $this->scope($actor);

            return $roleSlug === 'owner' ? $base : new ScopeContext(
                $base->gucPrefix, $base->accountId, $base->incarnation, $base->scopeId, $base->scopeMode,
                $base->visibleScopeIds, $base->actorId, $base->activeRoleId, $base->searchPath, $base->extensionGucs,
                activeRoleSlug: $roleSlug, scopeGucNoun: $base->scopeGucNoun,
            );
        });
        $db->method('connection')->willReturn($connection);
        $access = $this->createStub(AccessPipelinePort::class);
        $access->method('prepare')->willReturnCallback(function (string $permission) use ($connection, $actor, $canAccept, $roleSlug): PreparedAuthorization {
            self::assertSame(0, $connection->transactionLevel());
            if ($permission === 'tsk.task.accept' && !$canAccept) {
                throw new WireError('authorization_denied', 403, 'Denied by test access policy.');
            }

            return new PreparedAuthorization($connection, $this->account, $this->company, $actor, 'user', $actor, $this->roleId,
                $roleSlug, $actor, $this->roleId, 1, 1, 1, 1, 1, 1, $permission, ResolvedFieldPolicy::fromRules([]), mutation: true);
        });
        $access->method('execute')->willReturnCallback(fn (PreparedAuthorization $grant, callable $work) => $db->run($work));
        $tasks = new PgTaskRepository($db);
        $performance = new TaskPerformanceProjector($db, new PgPerformanceRepository($db));

        return [$db, $access, new TaskAccess($db, $access, $tasks), $tasks, $performance, new OutboxTaskEventPublisher($db, $tasks)];
    }

    protected function timerStart(PostgresConnection $connection): StartTimerAction
    {
        [$db, $access, $taskAccess, $tasks, $performance, $events] = $this->services($this->actor, $connection);

        return new StartTimerAction($taskAccess, $access, new TimerService(new PgTimerRepository($db), $tasks, $taskAccess, $performance, $events));
    }

    protected function assertWireProblem(int $status, string $code, callable $work): void
    {
        try {
            $work();
            self::fail('Expected '.$code);
        } catch (WireError|TaskRuleViolation $error) {
            self::assertSame($status, $error->status);
            self::assertSame($code, $error->errorCode);
        }
    }

    protected function soloTariffs(): TariffGatePort
    {
        $tariff = $this->createStub(TariffGatePort::class);
        $tariff->method('limitFor')->willReturnMap([
            [$this->account, 'tasks.max_coassignees', false, 1, true, '20'],
            [$this->account, 'tasks.max_checklist_items', false, 1, true, '200'],
        ]);
        $tariff->method('requireFeature')->willThrowException(new WireError('tariff_feature_disabled', 403, 'Solo feature is disabled.'));

        return $tariff;
    }

    protected function freshRuntime(): PostgresConnection
    {
        $database = (string) getenv('DB_DATABASE');
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', getenv('DB_HOST'), (int) getenv('DB_PORT'), $database);
        $pdo = new PDO($dsn, 'crm_core_runtime', (string) getenv('FLEXCRM_DB_PASSWORD_CRM_CORE_RUNTIME'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        PostgresIdentity::verify($pdo, $database, 'crm_core_runtime', restricted: true);

        return new PostgresConnection($pdo, $database);
    }

    protected function tearDown(): void
    {
        if (isset($this->runtime, $this->company)) {
            $this->tenantTx($this->runtime, function (PostgresConnection $db): void {
                foreach ([
                    'tsk_time_logs', 'tsk_timers', 'tsk_user_performance_daily', 'tsk_tasks', 'tsk_sprints',
                    'tsk_stages', 'tsk_projects',
                ] as $table) {
                    $db->table('tasks.'.$table)->where('company_id', $this->company)->delete();
                }
                $db->table('tasks.tsk_task_types')->where('company_id', $this->company)->whereNotNull('parent_type_id')->delete();
                $db->table('tasks.tsk_task_types')->where('company_id', $this->company)->delete();
            });
        }
        parent::tearDown();
    }
}
