<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Tests\Integration;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\SmartProcesses\Application\Wakeups\Services\IndexBackfillHandler;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\PostgresConnection;

require_once __DIR__.'/SmartProcessPostgresTestCase.php';

final class StrategyCProjectionAndOrphanPurgeTest extends SmartProcessPostgresTestCase
{
    public function testMutationsMaintainAllFourProjectionsAndEnforceScopedUniqueness(): void
    {
        $entity = $this->createEntity('equipment', $this->fields());
        $data = ['label' => 'Excavator', 'units' => 12, 'logged' => '2026-07-14', 'linked' => $this->actor];
        $record = $this->data($this->dispatch('POST', '/equipment/records', ['title' => 'A', 'data' => $data]), 201);
        self::assertSame([1, 1, 1, 1], $this->projectionCounts($record['id']));
        $conflict = $this->dispatch('POST', '/equipment/records', ['title' => 'B', 'data' => ['label' => ' excavator '] + $data]);
        self::assertSame(409, $conflict->getStatusCode());
        $rows = $this->data($this->dispatch('GET', '/equipment/records?search_field=label&search=cava'), 200);
        self::assertSame([$record['id']], array_column($rows, 'id'));
        $this->data($this->dispatch('PATCH', '/equipment/records/'.$record['id'], [
            'version' => 1, 'data' => ['logged' => null, 'label' => 'Loader'],
        ]), 200);
        self::assertSame([1, 1, 0, 1], $this->projectionCounts($record['id']));

        $this->tenantTx($this->runtime, static function (PostgresConnection $db) use ($record, $entity): void {
            $db->table('tasks.proc_records')->where('id', $record['id'])->where('entity_def_id', $entity['id'])->delete();
        });
        self::assertSame([0, 0, 0, 0], $this->projectionCounts($record['id']));
    }

    public function testTaskWritesAndPhysicalDeletesMaintainAllFourProjections(): void
    {
        $this->createEntity('task_fixture', $this->fields());
        $type = UuidV7::generate();
        $this->tenantTx($this->runtime, function (PostgresConnection $db) use ($type): void {
            $schema = UuidV7::generate();
            $db->table('tasks.proc_field_schemas')->insert(['id' => $schema, 'company_id' => $this->company,
                'code' => 'task_fixture', 'owner_kind' => 'task_type', 'name' => 'Task fixture']);
            $db->insert(<<<'SQL'
                INSERT INTO tasks.proc_field_defs (company_id, schema_id, field_key, field_type, is_indexed, index_state)
                SELECT company_id, ?, field_key, field_type, true, 'ready' FROM tasks.proc_field_defs WHERE company_id = ?
                SQL, [$schema, $this->company]);
            $db->table('tasks.tsk_task_types')->insert(['id' => $type, 'company_id' => $this->company,
                'slug' => 'fixture', 'field_schema_id' => $schema]);
        });
        $task = $this->seedTask($this->actor, ['task_type_id' => $type, 'custom_data' => json_encode(
            ['label' => 'Task index', 'units' => 50, 'logged' => '2026-07-14', 'linked' => $this->actor], JSON_THROW_ON_ERROR,
        )]);
        self::assertSame([1, 1, 1, 1], $this->projectionCounts($task));
        $this->tenantTx($this->runtime, static function (PostgresConnection $db) use ($task): void {
            $db->table('tasks.tsk_tasks')->where('id', $task)->update(['custom_data' => '{"label":"Changed"}']);
        });
        self::assertSame([1, 0, 0, 0], $this->projectionCounts($task));
        $this->tenantTx($this->runtime, static function (PostgresConnection $db) use ($task): void {
            $db->table('tasks.tsk_tasks')->where('id', $task)->delete();
        });
        self::assertSame([0, 0, 0, 0], $this->projectionCounts($task));
    }

    public function testDirectRecordWritesMaintainProjectionsAndRejectDuplicates(): void
    {
        $entity = $this->createEntity('direct', $this->fields());
        $data = ['label' => 'First', 'units' => 12, 'logged' => '2026-07-14', 'linked' => $this->actor];
        $insert = fn (PostgresConnection $db, array $values): string => $db->table('tasks.proc_records')->insertGetId([
            'company_id' => $this->company, 'entity_def_id' => $entity['id'], 'owner_id' => $this->actor,
            'stage_id' => $entity['stages'][0]['id'], 'title' => 'Direct', 'data' => json_encode($values, JSON_THROW_ON_ERROR),
        ]);
        $first = $this->tenantTx($this->runtime, fn (PostgresConnection $db): string => $insert($db, $data));
        self::assertSame([1, 1, 1, 1], $this->projectionCounts($first));
        $this->assertSqlState('23505', fn () => $this->tenantTx($this->runtime, fn (PostgresConnection $db): string => $insert($db, $data)));
        $second = $this->tenantTx($this->runtime, fn (PostgresConnection $db): string => $insert($db, ['label' => 'Second'] + $data));
        $update = static fn (PostgresConnection $db, string $value): int => $db->table('tasks.proc_records')->where('id', $second)
            ->update(['data' => $value]);
        $this->assertSqlState('23505', fn () => $this->tenantTx($this->runtime, fn (PostgresConnection $db): int => $update($db, '{"label":"first"}')));
        self::assertSame([1, 1, 1, 1], $this->projectionCounts($second));
        $this->tenantTx($this->runtime, fn (PostgresConnection $db): int => $update($db, '{"label":"Updated"}'));
        self::assertSame([1, 0, 0, 0], $this->projectionCounts($second));
        self::assertSame([$second], array_column($this->data($this->dispatch('GET', '/direct/records?search_field=label&search=dated'), 200), 'id'));
    }

    public function testBackfillEnablesFilteringOnlyAfterItsFinalChunk(): void
    {
        $this->createEntity('requests', [['key' => 'priority', 'type' => 'integer']]);
        $record = $this->data($this->dispatch('POST', '/requests/records', ['title' => 'Prioritized', 'data' => ['priority' => 5]]), 201);
        $this->data($this->dispatch('POST', '/requests/records', ['title' => 'Unprioritized']), 201);
        self::assertSame(['index_state' => 'backfilling'], $this->data($this->dispatch(
            'PATCH', '/entities/requests/fields/priority/index', ['is_indexed' => true],
        ), 200));
        $filter = rawurlencode('{"filters":{"op":"eq","field":"data.priority","value":5}}');
        self::assertSame(400, $this->dispatch('GET', '/requests/records?view='.$filter)->getStatusCode());

        $job = $this->tenantTx($this->runtime, fn (PostgresConnection $db) => $db->table('tasks.sys_wakeups')
            ->where('company_id', $this->company)->where('wakeup_type', 'proc.idx_backfill')->first());
        $time = new DateTimeImmutable($job->due_at);
        $wakeup = new WakeupSchedule(WakeupTypeRegistry::IndexBackfill, $job->dedupe_key, $job->entity_type, $job->entity_id,
            $time, json_decode($job->payload_json, flags: JSON_THROW_ON_ERROR));
        $handler = $this->app->make(IndexBackfillHandler::class);
        $lease = new WakeupContext($job->id, $this->company, $wakeup, 'test', '1', $time, 1, 0.0);
        self::assertSame(WakeupOutcome::Done, $this->tenantTx($this->worker,
            fn (PostgresConnection $db): WakeupOutcome => $handler->handle($db, $this->scope(), $lease)));
        self::assertSame([0, 1, 0, 0], $this->projectionCounts($record['id']));
        $rows = $this->data($this->dispatch('GET', '/requests/records?view='.$filter), 200);
        self::assertSame([$record['id']], array_column($rows, 'id'));

        $uri = '/requests/records?limit=1&view='.rawurlencode('{"sort":[{"field":"data.priority","direction":"asc"}]}');
        $page = $this->dispatch('GET', $uri);
        self::assertSame([$record['id']], array_column($this->data($page, 200), 'id'));
        $cursor = json_decode((string) $page->getContent(), true, flags: JSON_THROW_ON_ERROR)['cursor'];
        $next = $this->data($this->dispatch('GET', $uri.'&cursor='.rawurlencode(json_encode($cursor, JSON_THROW_ON_ERROR))), 200);
        self::assertSame(['Unprioritized'], array_column($next, 'title'));
    }

    private function fields(): array
    {
        return [
            ['key' => 'label', 'type' => 'string', 'is_indexed' => true, 'is_trgm_indexed' => true, 'is_unique' => true],
            ['key' => 'units', 'type' => 'integer', 'is_indexed' => true],
            ['key' => 'logged', 'type' => 'date', 'is_indexed' => true],
            ['key' => 'linked', 'type' => 'user_ref', 'is_indexed' => true],
        ];
    }
}
