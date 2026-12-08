<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Tasks\Application\Kpi\Actions\ReadTaskPerformanceAction;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TasksHttpBoundary;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgPerformanceRepository;
use Illuminate\Database\PostgresConnection;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/TasksCorePostgresTestCase.php';

#[Group('TasksCore')]
final class TasksRlsAndTariffIsolationTest extends TasksCorePostgresTestCase
{
    public function testRuntimeRlsBlocksReadsUpdatesAndWritesAcrossCompanies(): void
    {
        $task = $this->seedTask($this->actor);
        $other = UuidV7::generate();
        $this->tenantTx($this->runtime, function (PostgresConnection $db) use ($task): void {
            self::assertSame(0, $db->table('tasks.tsk_tasks')->where('id', $task)->count());
            self::assertSame(0, $db->table('tasks.tsk_tasks')->where('id', $task)->update(['title' => 'Wrong company']));
        }, company: $other);
        $this->assertSqlState('42501', fn () => $this->tenantTx($this->runtime, fn (PostgresConnection $db): bool =>
            $db->table('tasks.tsk_tasks')->insert([
                'company_id' => $other, 'title' => 'Wrong company', 'author_id' => $this->actor, 'assignee_id' => $this->actor,
            ])));
    }

    public function testTaskTypeCannotNestTwoLevelsOrReparentWithChildren(): void
    {
        $type = fn (string $slug, ?string $parent = null): string => $this->tenantTx($this->runtime, fn (PostgresConnection $db): string =>
            $db->table('tasks.tsk_task_types')->insertGetId(['company_id' => $this->company, 'slug' => $slug, 'parent_type_id' => $parent]));
        $root = $type('root');
        $child = $type('child', $root);
        $otherRoot = $type('another');
        $this->assertSqlState('23514', fn () => $type('too-deep', $child));
        $this->assertSqlState('23514', fn () => $this->tenantTx($this->runtime, fn (PostgresConnection $db): int =>
            $db->table('tasks.tsk_task_types')->where('id', $root)->update(['parent_type_id' => $otherRoot])));
    }

    public function testSoloKpiReturnsFeatureDisabledForAdmittedActor(): void
    {
        foreach (['owner', 'super_admin'] as $roleSlug) {
            [$db, $access] = $this->services($this->actor, roleSlug: $roleSlug);
            $read = new ReadTaskPerformanceAction($db, $this->soloTariffs(), $access, new PgPerformanceRepository($db));
            $response = (new TasksHttpBoundary())->handle(Request::create('/api/v1/tasks/kpi/performance'), static fn () => $read->execute());

            self::assertSame(403, $response->getStatusCode());
            self::assertSame('tariff_feature_disabled', json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error_code']);
        }
    }
}
