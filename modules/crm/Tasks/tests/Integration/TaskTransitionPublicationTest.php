<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/TasksCorePostgresTestCase.php';

#[Group('TasksCore')]
final class TaskTransitionPublicationTest extends TasksCorePostgresTestCase
{
    private static function mismatches(): iterable
    {
        $wrong = '01950000-0000-7000-8000-0000000000ff';
        yield 'tenant' => [['accountId' => $wrong]];
        yield 'company' => [['scopeId' => $wrong]];
        yield 'origin kind' => [['originScopeType' => 'department']];
        yield 'origin id' => [['originScopeId' => $wrong]];
        yield 'actor' => [['actorId' => $wrong]];
        yield 'actor type' => [['actorType' => 'ai_agent']];
        yield 'active role' => [['activeRoleId' => $wrong]];
        yield 'task stream' => [['orderingKey' => 'tsk:task:'.$wrong]];
        yield 'revision' => [['revision' => 1]];
        yield 'event kind' => [['eventType' => 'tsk.task.completed']];
        yield 'payload company' => [[], ['company_id' => $wrong]];
        yield 'payload task' => [[], ['task_id' => $wrong]];
        yield 'assignee' => [[], ['assignee_id' => $wrong]];
        yield 'from status' => [[], ['from_status' => 'waiting']];
        yield 'to status' => [[], ['status' => 'waiting']];
        yield 'action' => [[], ['action' => 'resume']];
        yield 'missing ai delivery' => [[], [], ['comms']];
        yield 'missing comms delivery' => [[], [], ['ai']];
    }

    public function testTransitionRequiresItsOwnPublicationAndDeliveries(): void
    {
        $task = $this->seedTask($this->actor);
        foreach (self::mismatches() as $label => $case) {
            [$fields, $payload, $consumers] = $case + [[], [], ['comms', 'ai']];
            $this->rejectsMissingPublication(function (PostgresConnection $db) use ($task, $fields, $payload, $consumers): void {
                $this->apply($db, $task, 1, 'start');
                $this->publish($db, $task, $fields, $payload, $consumers);
            }, $label);
            self::assertSame('open', $this->tenantTx($this->runtime, fn (PostgresConnection $db) =>
                $db->table('tasks.tsk_tasks')->where('id', $task)->value('status')), $label);
            self::assertSame(0, $this->admin->table('integration.events')->where('stream_key', 'tsk:task:'.$task)->count(), $label);
        }
    }

    public function testPublishedPreviouslyCannotSatisfyTheTransition(): void
    {
        $task = $this->seedTask($this->actor);
        $this->tenantTx($this->runtime, fn (PostgresConnection $db) => $this->publish($db, $task));
        $this->rejectsMissingPublication(fn (PostgresConnection $db) => $this->apply($db, $task, 1, 'start'));
        self::assertSame(1, $this->admin->table('integration.events')->where('stream_key', 'tsk:task:'.$task)->count());
    }

    public function testChangingContextAfterTheUpdateCannotReplaceTheTransitionActor(): void
    {
        $task = $this->seedTask($this->actor);
        $other = UuidV7::generate();
        $this->rejectsMissingPublication(function (PostgresConnection $db) use ($task, $other): void {
            $this->apply($db, $task, 1, 'start');
            $db->selectOne("SELECT set_config('flexcrm.actor_id', ?, true)", [$other], false);
            $this->publish($db, $task, ['actorId' => $other]);
        });
    }

    public function testEachQueuedVersionKeepsItsOwnActorRoleAndEvents(): void
    {
        $task = $this->seedTask($this->actor);
        $other = UuidV7::generate();
        $role = UuidV7::generate();
        $this->tenantTx($this->runtime, function (PostgresConnection $db) use ($task, $other, $role): void {
            $this->apply($db, $task, 1, 'start');
            $this->publish($db, $task);
            $db->selectOne("SELECT set_config('flexcrm.actor_id', ?, true), set_config('flexcrm.active_role_id', ?, true)", [$other, $role], false);
            $this->apply($db, $task, 2, 'pause');
            $this->publish($db, $task, ['actorId' => $other, 'activeRoleId' => $role, 'revision' => 3, 'orderingSeq' => 2],
                ['from_status' => 'in_progress', 'status' => 'waiting', 'action' => 'pause']);
        });
        [$scoped, , , $repository] = $this->services($this->actor);
        $details = $scoped->run(fn () => $repository->details($this->company, $task));
        self::assertSame('waiting', $details['status']);
        self::assertSame([], array_intersect(['transition_account_id', 'transition_actor_id', 'transition_role_id'], array_keys($details)));
        self::assertSame(2, $this->admin->table('integration.events')->where('stream_key', 'tsk:task:'.$task)->count());
    }

    public function testEveryRequiredKindNeedsBothDeliveries(): void
    {
        $task = $this->seedTask($this->actor);
        $this->rejectsMissingPublication(function (PostgresConnection $db) use ($task): void {
            $this->apply($db, $task, 1, 'start');
            $this->publish($db, $task);
            $this->apply($db, $task, 2, 'complete');
            $fields = ['revision' => 3, 'orderingSeq' => 2];
            $payload = ['from_status' => 'in_progress', 'status' => 'done', 'action' => 'complete'];
            $this->publish($db, $task, $fields, $payload);
            $this->publish($db, $task, ['eventType' => 'tsk.task.completed', 'orderingSeq' => 3] + $fields, $payload, ['comms']);
        });
    }

    public function testRuntimeCannotSupplyOrReplaceTransitionContext(): void
    {
        $task = $this->seedTask($this->actor);
        $this->assertSqlState('42501', fn () => $this->tenantTx($this->runtime, fn (PostgresConnection $db) =>
            $db->table(TaskTable::Tasks->qualified($db))->insert([
                'company_id' => $this->company, 'author_id' => $this->actor, 'assignee_id' => $this->actor,
                'title' => 'Forged transition context', 'transition_actor_id' => $this->actor,
            ])));
        $this->assertSqlState('42501', fn () => $this->tenantTx($this->runtime, fn (PostgresConnection $db) =>
            $db->table(TaskTable::Tasks->qualified($db))->where('id', $task)->update(['transition_role_id' => $this->roleId])));
        $this->assertSqlState('42501', fn () => $this->tenantTx($this->runtime, function (PostgresConnection $db) use ($task): void {
            $db->selectOne("SELECT set_config('flexcrm.fsm_guard_token', repeat('a', 32), true)", [], false);
            $db->table(TaskTable::Tasks->qualified($db))->where('id', $task)->update(['status' => 'done']);
        }));
    }

    public function testOnlyTheTaskOwnerReceivesThePublicationCheck(): void
    {
        $signature = 'integration.has_current_crm_publication_v1(uuid,uuid,uuid,uuid,text,text,bigint,jsonb,text[])';
        foreach (['crm_core_runtime', 'crm_core_worker', 'feed_runtime', 'crm_core_owner'] as $role) {
            $rights = $this->admin->selectOne(<<<'SQL'
                SELECT has_function_privilege(?, ?, 'EXECUTE') AS can_verify,
                    has_table_privilege(?, 'integration.events', 'SELECT') AS can_read_events,
                    has_table_privilege(?, 'integration.deliveries', 'SELECT') AS can_read_deliveries
                SQL, [$role, $signature, $role, $role]);
            self::assertSame($role === 'crm_core_owner', $rights->can_verify);
            self::assertFalse($rights->can_read_events);
            self::assertFalse($rights->can_read_deliveries);
        }
    }

    private function apply(PostgresConnection $db, string $task, int $version, string $action): void
    {
        self::assertSame($version + 1, $db->scalar('SELECT tasks.apply_task_transition(?, ?, ?, ?, NULL)',
            [$this->company, $task, $version, $action], false));
    }

    private function publish(PostgresConnection $db, string $task, array $fields = [], array $payload = [], array $consumers = ['comms', 'ai']): void
    {
        $writer = new OutboxWriter(rejectFloats: true);
        $event = $writer->buildEnvelope(...($fields + [
            'eventId' => UuidV7::generate(), 'eventType' => 'tsk.task.status_changed', 'producerCell' => 'crm',
            'routingScope' => 'intra_account', 'accountId' => $this->account, 'scopeId' => $this->company,
            'originScopeType' => 'company', 'originScopeId' => $this->company, 'actorType' => 'human',
            'actorId' => $this->actor, 'activeRoleId' => $this->roleId, 'orderingKey' => 'tsk:task:'.$task,
            'orderingSeq' => 1, 'revision' => 2, 'traceparent' => '00-'.str_repeat('1', 32).'-'.str_repeat('2', 16).'-00',
            'payload' => $payload + ['company_id' => $this->company, 'task_id' => $task, 'assignee_id' => $this->actor,
                'from_status' => 'open', 'status' => 'in_progress', 'action' => 'start'],
        ]));
        self::assertSame($event->eventId, $writer->write($db, $event, $consumers)->eventId);
    }

    private function rejectsMissingPublication(callable $work, string $label = ''): void
    {
        try {
            $this->tenantTx($this->runtime, function (PostgresConnection $db) use ($work): void {
                $work($db);
                $db->statement('SET CONSTRAINTS tasks.trg_tsk_task_transition_events IMMEDIATE');
            });
            self::fail('The transition committed without its publication. '.$label);
        } catch (QueryException $error) {
            self::assertSame('42501', $error->getCode(), $label);
            self::assertStringContainsString('tsk_transition_events_required', $error->getMessage(), $label);
        }
    }
}
