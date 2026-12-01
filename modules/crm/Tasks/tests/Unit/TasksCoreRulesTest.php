<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Tasks\Application\Kpi\Actions\ReadTaskPerformanceAction;
use FlexCrm\Modules\Tasks\Application\Kpi\Ports\PerformanceRepository;
use FlexCrm\Modules\Tasks\Application\Kpi\Services\TaskPerformanceProjector;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskQuota;
use FlexCrm\Modules\Tasks\Domain\Kpi\PerformanceMetric;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRules;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use FlexCrm\Modules\Tasks\Domain\TimeLog\ActiveTimer;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\ParticipantController;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\PlanningController;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\RequiresPermission;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TaskController;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TasksHttpBoundary;
use FlexChassis\Kernel\Entitlements\RequiresEntitlement;
use ReflectionClass;
use ReflectionMethod;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

#[Group('TasksCore')]
final class TasksCoreRulesTest extends TestCase
{
    /** @return iterable<string, array{string, TaskTransition}> */
    public static function deniedParticipants(): iterable
    {
        foreach (['author', 'coassignee', 'watcher', 'superadmin'] as $actor) {
            yield $actor.' submit' => [$actor, TaskTransition::Submit];
            yield $actor.' complete' => [$actor, TaskTransition::Complete];
        }
    }

    #[DataProvider('deniedParticipants')]
    public function testSubmitAndCompleteRequireExactAssignee(string $actor, TaskTransition $action): void
    {
        $this->assertError(403, 'tsk_assignee_only', fn () =>
            TaskRules::assertTransition($this->task(), $actor, $action, true, null));
    }

    public function testAssigneeMaySubmitAndCompleteWhenAcceptanceIsOptional(): void
    {
        foreach ([TaskTransition::Submit, TaskTransition::Complete] as $action) {
            TaskRules::assertTransition($this->task(), 'assignee', $action, false, null);
            self::assertContains('in_progress', $action->sources());
        }
    }

    public function testRequiredAcceptanceBlocksComplete(): void
    {
        $this->assertError(409, 'tsk_invalid_transition', fn () => TaskRules::assertTransition(
            $this->task(requiresAcceptance: true), 'assignee', TaskTransition::Complete, false, null,
        ));
    }

    public function testRejectRequiresReasonAndReviewAuthority(): void
    {
        $task = $this->task('review');
        $this->assertError(422, 'validation_failed', fn () => TaskRules::assertTransition($task, 'author', TaskTransition::Reject, false, '  '));
        $this->assertError(403, 'authorization_denied', fn () => TaskRules::assertTransition($task, 'coassignee', TaskTransition::Reject, false, 'Rework'));
        TaskRules::assertTransition($task, 'author', TaskTransition::Reject, false, 'Rework');
        TaskRules::assertTransition($task, 'manager', TaskTransition::Accept, true, null);
        self::assertSame('done', TaskTransition::Accept->target());
    }

    public function testGraphRespectsNamedActionsAndTerminalStates(): void
    {
        $this->assertError(409, 'tsk_invalid_transition', fn () => TaskRules::assertTransition(
            $this->task('waiting'), 'assignee', TaskTransition::Start, true, null,
        ));
        self::assertArrayNotHasKey('done', TaskTransition::graph());
        self::assertArrayNotHasKey('cancelled', TaskTransition::graph());
    }

    public function testChecklistRejectsWatcherAndAllowsParticipants(): void
    {
        $this->assertError(403, 'authorization_denied', fn () => TaskRules::assertChecklistEditor($this->task(), 'watcher'));
        foreach (['assignee', 'coassignee', 'author'] as $actor) {
            TaskRules::assertChecklistEditor($this->task(), $actor);
        }
    }

    public function testClassCCapsUseExactLimits(): void
    {
        TaskQuota::assertRoom(19, '20');
        TaskQuota::assertRoom(199, '200');
        TaskQuota::assertRoom(500, null);
        $this->assertError(402, 'quota_exceeded', fn () => TaskQuota::assertRoom(20, '20'));
        $this->assertError(402, 'quota_exceeded', fn () => TaskQuota::assertRoom(200, '200'));
    }

    public function testKpiUsesAssigneeForTaskCountsAndActualLoggerForSeconds(): void
    {
        $db = $this->createStub(ScopedDatabasePort::class);
        $connection = $this->createStub(Connection::class);
        $db->method('connection')->willReturn($connection);
        $metrics = [];
        $repo = $this->createMock(PerformanceRepository::class);
        $repo->expects(self::exactly(6))->method('increment')->willReturnCallback(
            function (Connection $writeDb, string $company, string $user, string $day, PerformanceMetric $metric, int $amount) use (&$metrics, $connection): void {
                self::assertSame($connection, $writeDb);
                self::assertSame('company', $company);
                self::assertSame('2026-04-04', $day);
                $metrics[$metric->value] = [$user, $amount];
            },
        );
        $projector = new TaskPerformanceProjector($db, $repo);
        $task = $this->task();
        $instant = new DateTimeImmutable('2026-04-05T00:30:00+02:00');
        $projector->assigned($task, $instant);
        $projector->transitioned($task, TaskTransition::Submit, $instant);
        $projector->transitioned($task, TaskTransition::Reject, $instant);
        $projector->transitioned($task, TaskTransition::Accept, $instant);
        $projector->logged('company', 'coassignee', $instant, 3600);
        self::assertSame([
            'assigned' => ['assignee', 1], 'submitted' => ['assignee', 1], 'rework_reject' => ['assignee', 1],
            'completed' => ['assignee', 1], 'on_time' => ['assignee', 1], 'logged_seconds' => ['coassignee', 3600],
        ], $metrics);
    }

    public function testElapsedTimeUsesWholeSecondsAndCapsAt24Hours(): void
    {
        $timer = new ActiveTimer('timer', 'task', 'actor', new DateTimeImmutable('2026-04-05T00:00:00.900000+00:00'));
        self::assertSame(1, $timer->elapsedSeconds(new DateTimeImmutable('2026-04-05T00:00:01.100000+00:00')));
        self::assertSame(2, $timer->elapsedSeconds(new DateTimeImmutable('2026-04-05T00:00:03.100000+00:00')));
        self::assertSame(86400, $timer->elapsedSeconds(new DateTimeImmutable('2026-04-08T00:00:00+00:00')));
    }

    public function testSuperAdminKpiReturnsFeatureDisabledBeforeQuery(): void
    {
        $db = $this->createStub(ScopedDatabasePort::class);
        $scope = new ScopeContext('flexcrm', 'account', 'incarnation', 'company', ScopeMode::Scoped, ['company'],
            'actor', 'role', SchemaSearchPath::from(['tasks']), activeRoleSlug: 'super_admin', scopeGucNoun: 'company');
        $db->method('scope')->willReturn($scope);
        $db->method('run')->willReturnCallback(static fn (callable $fn) => $fn());
        $tariff = $this->createMock(TariffGatePort::class);
        $tariff->expects(self::once())->method('requireFeature')->with('account', 'tasks.recurrence_dependencies_kpi')
            ->willThrowException(new WireError('tariff_feature_disabled', 403, 'The feature is disabled.'));
        $access = $this->createMock(AccessPipelinePort::class);
        $access->expects(self::never())->method('execute');
        $repo = $this->createMock(PerformanceRepository::class);
        $repo->expects(self::never())->method('performance');
        $read = new ReadTaskPerformanceAction($db, $tariff, $access, $repo);

        $response = (new TasksHttpBoundary())->handle(Request::create('/api/v1/tasks/kpi/performance'), static fn () => $read->execute());
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('tariff_feature_disabled', json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error_code']);
    }

    public function testControllersCarryExplicitPermissionAndEntitlementAttributesAndBoundaryRendersRetryableViolations(): void
    {
        foreach ([TaskController::class, PlanningController::class, ParticipantController::class] as $controller) {
            foreach ((new ReflectionClass($controller))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                self::assertNotSame([], $method->getAttributes(RequiresPermission::class), $controller.'::'.$method->getName());
                self::assertNotSame([], $method->getAttributes(RequiresEntitlement::class), $controller.'::'.$method->getName());
            }
        }

        $response = (new TasksHttpBoundary())->handle(
            Request::create('/api/v1/tasks/tasks'),
            static fn () => throw TaskRuleViolation::conflict('stale_version', 'Retry.', retryable: true),
        );
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('1', $response->headers->get('Retry-After'));
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($body['retryable']);
        self::assertSame('stale_version', $body['error_code']);
    }

    private function task(string $status = 'in_progress', bool $requiresAcceptance = false): TaskSnapshot
    {
        return new TaskSnapshot('task', 'company', 'author', 'assignee', $status, $requiresAcceptance, 1,
            new DateTimeImmutable('2026-04-05T00:00:00+00:00'), coassigneeIds: ['coassignee']);
    }

    private function assertError(int $status, string $code, callable $work): void
    {
        try {
            $work();
            self::fail('Expected '.$code);
        } catch (WireError|TaskRuleViolation $error) {
            self::assertSame($status, $error->status);
            self::assertSame($code, $error->errorCode);
        }
    }
}
