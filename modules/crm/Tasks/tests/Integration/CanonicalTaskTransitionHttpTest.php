<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityRelationRepository;
use FlexCrm\Modules\Workflows\Infrastructure\Outbox\EntityUpdateConsumer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__.'/CanonicalCreateTaskHttpTest.php';

#[Group('pg-integration')]
final class CanonicalTaskTransitionHttpTest extends CanonicalTaskHttpTestCase
{
    protected function taskFeatures(): array
    {
        return ['tasks.core.enabled' => true, 'tasks.processes.enabled' => true];
    }

    public static function relationChanges(): array
    {
        return ['link' => [true], 'unlink historical edge' => [false]];
    }

    #[DataProvider('relationChanges')]
    public function test_task_status_and_relation_deliveries_share_a_fenced_workflows_cursor(bool $link): void
    {
        $this->taskGrant('tasks.task.create');
        $this->taskGrant('tasks.task.transition');
        $task = $this->createTask('Anchor');
        $other = $this->createTask('Related');
        foreach ([
            ['core.entity.created.v1', 'entity_id', 'workflows.auto_core_created'],
            ['tasks.task.created.v1', 'task_id', 'workflows.auto_tasks_created'],
        ] as [$type, $field, $consumer]) {
            $created = $this->admin->table('integration.events')->where('event_type', $type)
                ->whereRaw('payload_jcs::jsonb ->> ? = ?', [$field, $task])->sole();
            self::assertSame(1, $created->stream_seq);
            self::assertTrue($this->admin->table('integration.deliveries')->where('event_id', $created->event_id)
                ->where('consumer_name', $consumer)->where('stream_seq', 1)->exists());
        }
        $route = '/api/v1/tasks/'.$task.'/transition';
        $first = ['targetStatus' => 'in_progress', 'expectedVersion' => 1];
        $firstKey = ['Idempotency-Key' => 'first-transition'];

        self::assertSame(403, $this->accessRequest('POST', $route, $first, $firstKey)->getStatusCode());
        $this->taskGrant('tsk.task.edit');
        $trace = [];
        $capture = true;
        $this->app['events']->listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$trace, &$capture): void {
            if (!$capture || $query->connectionName !== 'tenant') {
                return;
            }
            $operation = match (true) {
                str_contains($query->sql, 'FROM access.acc_epoch_fence') && str_contains($query->sql, 'FOR SHARE') => 'grant',
                str_contains($query->sql, 'tasks.apply_task_transition') => 'transition',
                preg_match('/"integration"\.publish_(?:ordered_)?event_v1/i', $query->sql) === 1 => 'event',
                str_contains($query->sql, 'integration.store_operation_v1') => 'receipt',
                default => null,
            };
            if ($operation !== null) {
                $trace[$operation][] = $query->connection->getPdo()->query(
                    "SELECT session_user, current_user, pg_backend_pid(), pg_current_xact_id()::text, current_setting('flexcrm.account_id')"
                )->fetch(PDO::FETCH_NUM);
            }
        });
        $started = self::json($this->accessRequest('POST', $route, $first, $firstKey), 200);
        $capture = false;
        self::assertCount(2, $trace['grant']);
        self::assertCount(1, $trace['transition']);
        self::assertGreaterThanOrEqual(2, count($trace['event']));
        self::assertCount(1, $trace['receipt']);
        foreach (array_merge(...array_values($trace)) as $session) {
            self::assertSame($trace['receipt'][0], $session);
        }
        self::assertSame(['crm_core_runtime', 'crm_core_runtime', $this->accountId],
            [$trace['receipt'][0][0], $trace['receipt'][0][1], $trace['receipt'][0][4]]);
        self::assertSame(['open', 'in_progress', 2], [$started['previousStatus'], $started['currentStatus'], $started['newVersion']]);

        $edge = [
            'company_id' => $this->activeCompany, 'source_type' => 'tasks.task', 'source_id' => $task,
            'target_type' => 'tasks.task', 'target_id' => $other, 'relation_kind' => 'related',
            'metadata' => [], 'created_by_actor_id' => self::ACTOR,
        ];
        $relationId = $link ? null : $this->admin->table('entities.entity_relations')->insertGetId(['metadata' => '{}'] + $edge);
        // Reject the target endpoint after the source publication has already succeeded inside the same transaction.
        $quotedTarget = $this->admin->getPdo()->quote($other);
        $this->admin->statement("ALTER TABLE integration.events ADD CONSTRAINT fail_relation_target_for_test CHECK (
            event_type <> 'core.entity.updated.v1' OR payload_jcs::jsonb ->> 'entity_id' IS DISTINCT FROM {$quotedTarget})");
        $published = $this->admin->table('integration.events')->count();
        try {
            $this->changeRelation($edge, $relationId);
            self::fail('Publishing the second endpoint must abort the relation transaction.');
        } catch (QueryException $error) {
            self::assertSame('23514', $error->getCode());
        }
        self::assertSame($published, $this->admin->table('integration.events')->count());
        self::assertSame($link ? null : 'active', $this->admin->table('entities.entity_relations')
            ->where('source_id', $task)->where('target_id', $other)->value('relation_state'));
        $this->admin->statement('ALTER TABLE integration.events DROP CONSTRAINT fail_relation_target_for_test');
        $changed = $this->changeRelation($edge, $relationId);
        $repeat = $this->changeRelation($edge, $relationId);
        if ($link) {
            self::assertTrue($changed['changed']);
            self::assertFalse($repeat['changed']);
        } else {
            self::assertSame('archived', $changed['relation_state']);
            self::assertNull($repeat);
        }
        $this->admin->table('workflows.automation_rules')->insert([
            'account_id' => $this->accountId, 'company_id' => $this->activeCompany, 'name' => 'Track entity changes',
            'entity_type' => 'tasks.task', 'rule_kind' => 'stage_robots', 'trigger_event' => 'field_changed', 'created_by_user_id' => self::ACTOR,
        ]);

        $pause = ['targetStatus' => 'waiting', 'expectedVersion' => 2];
        $lastKey = ['Idempotency-Key' => 'pause-after-link'];
        $this->admin->statement("ALTER TABLE integration.idempotency_keys ADD CONSTRAINT fail_pause_for_test CHECK (idempotency_key <> 'pause-after-link')");
        $before = $this->admin->table('integration.events')->count();
        $failed = $this->accessRequest('POST', $route, $pause, $lastKey);
        self::assertSame(500, $failed->getStatusCode(), (string) $failed->getContent());
        self::assertSame($before, $this->admin->table('integration.events')->count());
        self::assertSame(2, $this->admin->table('tasks.tsk_tasks')->where('id', $task)->value('version'));
        self::assertFalse($this->admin->table('integration.idempotency_keys')->where('idempotency_key', 'pause-after-link')->exists());
        $this->admin->statement('ALTER TABLE integration.idempotency_keys DROP CONSTRAINT fail_pause_for_test');

        $paused = self::json($this->accessRequest('POST', $route, $pause, $lastKey), 200);
        self::assertSame(3, $paused['newVersion']);
        self::assertEquals($started, self::json($this->accessRequest('POST', $route, array_reverse($first, true), $firstKey), 200));
        self::assertEquals($paused, self::json($this->accessRequest('POST', $route, $pause, $lastKey), 200));
        self::assertSame(409, $this->accessRequest('POST', $route, $first, ['Idempotency-Key' => 'stale-transition'])->getStatusCode());

        $updates = $this->admin->table('integration.events')->where('event_type', EntityUpdateConsumer::EVENT)
            ->whereRaw("payload_jcs::jsonb->>'entity_id' = ?", [$task])->orderBy('stream_seq')->get();
        self::assertSame([1, 2, 3], $updates->pluck('stream_seq')->all());
        self::assertCount(1, $updates->pluck('stream_key')->unique());
        $changes = $updates->map(static fn (object $row): array => json_decode($row->payload_jcs, true, flags: JSON_THROW_ON_ERROR)['changes'])->all();
        self::assertSame('in_progress', $changes[0]['status']);
        self::assertSame($link ? 'relation_linked' : 'relation_unlinked', $changes[1]['change']);
        self::assertSame('waiting', $changes[2]['status']);

        $this->useWorkerRole();
        // A crash between business commit and fenced ACK must not execute that rule twice.
        $this->admin->statement("ALTER TABLE integration.deliveries ADD CONSTRAINT fail_workflows_ack_for_test CHECK (consumer_name <> 'workflows.auto_core_updated' OR state <> 'acked')");
        try {
            $this->consume(new BufferedOutput());
            self::fail('The failed ACK must abort this fenced batch.');
        } catch (QueryException $error) {
            self::assertSame('23514', $error->getCode());
        }
        self::assertSame(1, $this->admin->table('workflows.automation_runs')->count());
        $this->admin->statement('ALTER TABLE integration.deliveries DROP CONSTRAINT fail_workflows_ack_for_test');
        $this->admin->table('integration.deliveries')->where('consumer_name', EntityUpdateConsumer::NAME)->where('state', 'leased')
            ->update(['lease_expires_at' => $this->admin->raw("clock_timestamp() - interval '1 second'")]);
        $this->assertConsumed(4); // Both ends of the edge publish an update.
        $this->assertConsumed(0);
        self::assertSame(3, $this->admin->table('integration.consumer_stream_cursors')->where('consumer_name', EntityUpdateConsumer::NAME)
            ->where('stream_key', $updates->first()->stream_key)->value('last_acked_seq'));
        $runs = $this->admin->table('workflows.automation_runs')->where('entity_ref', 'tasks.task:'.$task)->get();
        self::assertCount(3, $runs);
        self::assertSame(['succeeded'], $runs->pluck('status')->unique()->values()->all());
        self::assertEqualsCanonicalizing($updates->pluck('event_id')->all(), $runs->pluck('causation_id')->all());
    }

    public function test_current_field_permissions_apply_to_the_mutation_and_to_the_stored_receipt(): void
    {
        $this->taskGrant('tasks.task.create');
        $this->taskGrant('tsk.task.edit');
        $this->taskGrant('tasks.task.transition', ['default_mode' => 'read_write', 'fields' => [
            'status' => ['mode' => 'read_only'],
        ]]);
        $task = $this->createTask('Task field policy');
        $route = '/api/v1/tasks/'.$task.'/transition';
        $first = ['targetStatus' => 'in_progress', 'expectedVersion' => 1];
        $key = ['Idempotency-Key' => 'fls-transition'];
        $denied = self::json($this->accessRequest('POST', $route, $first, $key), 403);
        self::assertSame('access.field_write_forbidden', $denied['error_code']);
        self::assertSame(1, $this->admin->table('tasks.tsk_tasks')->where('id', $task)->value('version'));

        $this->taskGrant('tasks.task.transition');
        $started = self::json($this->accessRequest('POST', $route, $first, $key), 200);
        self::assertSame('in_progress', $started['currentStatus']);
        $this->taskGrant('tasks.task.transition', ['default_mode' => 'read_write', 'fields' => [
            'updated_at' => ['mode' => 'hidden'], 'id' => ['mode' => 'masked', 'mask_strategy' => 'phone_last4'],
        ]]);
        $projected = self::json($this->accessRequest('POST', $route, $first, $key), 200);
        self::assertStringStartsWith('***', $projected['taskId']);
        self::assertArrayNotHasKey('transitionedAtIso8601', $projected);
        self::assertSame(['open', 'in_progress'], [$projected['previousStatus'], $projected['currentStatus']]);
        self::assertSame(2, $this->admin->table('tasks.tsk_tasks')->where('id', $task)->value('version'));
    }

    public function test_required_review_uses_assignee_submission_and_the_authors_review_grant(): void
    {
        foreach (['tasks.task.create', 'tasks.task.transition', 'tsk.task.edit', 'tsk.task.complete'] as $permission) {
            $this->taskGrant($permission);
        }
        $task = self::json($this->accessRequest('POST', '/api/v1/tasks', ['title' => 'Review required', 'requiresAcceptance' => true]), 201)['taskId'];
        $route = '/api/v1/tasks/'.$task.'/transition';
        $change = fn (string $target, int $version, int $http = 200, ?string $reason = null): array => self::json(
            $this->accessRequest('POST', $route, ['targetStatus' => $target, 'expectedVersion' => $version] + ($reason === null ? [] : ['reason' => $reason])), $http);
        self::assertSame(2, $change('in_progress', 1)['newVersion']);
        self::assertSame('tasks.invalid_transition', $change('done', 2, 409)['error_code']);
        self::assertSame('access.authorization_denied', $change('review', 2, 403)['error_code']);
        $this->taskGrant('tsk.task.submit');
        self::assertSame(3, $change('review', 2)['newVersion']);
        self::assertSame('tasks.invalid_transition_input', $change('in_progress', 3, 422)['error_code']);
        self::assertSame(4, $change('in_progress', 3, reason: 'Correct the invoice')['newVersion']);
        self::assertSame(5, $change('review', 4)['newVersion']);
        $checklist = $this->admin->table('tasks.checklist_items');
        $item = $checklist->insertGetId([
            'company_id' => $this->activeCompany, 'task_id' => $task, 'title' => 'Invoice reviewed', 'is_mandatory' => true,
        ]);
        self::assertSame('tasks.dod_incomplete', $change('done', 5, 422)['error_code']);
        self::assertSame(1, $checklist->where('id', $item)->update([
            'is_completed' => true, 'completed_by_user_id' => self::ACTOR, 'completed_at' => $this->admin->raw('clock_timestamp()'),
        ]));
        self::assertSame(6, $change('done', 5)['newVersion']);
        self::assertSame([
            'tsk.task.status_changed', 'tsk.task.status_changed', 'tsk.task.submitted_for_review',
            'tsk.task.status_changed', 'tsk.task.rejected', 'tsk.task.status_changed', 'tsk.task.submitted_for_review',
            'tsk.task.status_changed', 'tsk.task.accepted', 'tsk.task.completed',
        ], $this->admin->table('integration.events')->where('stream_key', 'tsk:task:'.$task)->orderBy('stream_seq')->pluck('event_type')->all());
    }

    public static function reviewAuthorities(): array
    {
        return [
            'typed current reviewer' => [false, 'tasks.task.accept'],
            'typed historical reviewer' => [false, 'tsk.task.accept'],
            'typed author' => [false, null],
            'owner endpoint current reviewer' => [true, 'tasks.task.accept'],
            'owner endpoint historical reviewer' => [true, 'tsk.task.accept'],
            'owner endpoint author' => [true, null],
        ];
    }

    #[DataProvider('reviewAuthorities')]
    public function test_review_authority_and_publication_are_atomic_on_both_routes(bool $ownerRoute, ?string $reviewerKey): void
    {
        foreach (['tasks.task.transition', 'tasks.task.edit', 'tasks.task.submit', 'tasks.task.complete'] as $permission) {
            $this->taskGrant($permission);
        }
        $task = $this->admin->table('tasks.tasks')->insertGetId([
            'company_id' => $this->activeCompany, 'author_id' => $reviewerKey === null ? self::ACTOR : UuidV7::generate(),
            'assignee_id' => self::ACTOR, 'title' => 'Assigned for review', 'requires_acceptance' => true,
        ]);
        $path = '/api/v1/tasks/'.$task.'/transition';
        self::json($this->accessRequest('POST', $path, ['targetStatus' => 'in_progress', 'expectedVersion' => 1]), 200);
        self::json($this->accessRequest('POST', $path, ['targetStatus' => 'review', 'expectedVersion' => 2]), 200);
        $accept = fn () => $this->accessRequest('POST', $ownerRoute ? '/api/v1/tasks/'.$task.'/accept' : $path,
            $ownerRoute ? ['version' => 3] : ['targetStatus' => 'done', 'expectedVersion' => 3], ['Idempotency-Key' => 'acceptance']);
        $eventsBefore = $this->admin->table('integration.events')->count();
        $deliveriesBefore = $this->admin->table('integration.deliveries')->count();
        if ($reviewerKey === null) {
            $this->removeGrant('tasks.task.edit');
            self::json($accept(), 403);
            $this->taskGrant('tsk.task.edit');
        } else {
            self::json($accept(), 403);
            $this->taskGrant($reviewerKey);
            $other = $reviewerKey === 'tasks.task.accept' ? 'tsk.task.accept' : 'tasks.task.accept';
            $this->taskGrant($other, ['default_mode' => 'read_only']);
            self::json($accept(), 403);
            try {
                $this->tenant(function () use ($task): void {
                    $db = $this->app->make(ScopedDatabasePort::class);
                    $db->run(fn () => $db->connection()->scalar("SELECT tasks.apply_task_transition(?, ?, 3, 'accept', NULL)", [$this->activeCompany, $task], false));
                }, company: $this->activeCompany);
                self::fail('Conflicting grants must be denied by the database owner.');
            } catch (QueryException $error) {
                self::assertSame('42501', $error->getCode());
                self::assertStringContainsString('tsk_review_forbidden', $error->getMessage());
            }
            $this->removeGrant($other);

        }
        $this->admin->statement("ALTER TABLE integration.events ADD CONSTRAINT fail_review_audit_for_test CHECK (event_type <> 'tsk.task.completed')");
        self::assertSame($ownerRoute ? 422 : 500, $accept()->getStatusCode());
        self::assertSame($eventsBefore, $this->admin->table('integration.events')->count());
        self::assertSame($deliveriesBefore, $this->admin->table('integration.deliveries')->count());
        self::assertSame(3, $this->admin->table('tasks.tasks')->where('id', $task)->value('version'));
        self::assertFalse($this->admin->table('integration.idempotency_keys')->where('idempotency_key', 'acceptance')->exists());
        $this->admin->statement('ALTER TABLE integration.events DROP CONSTRAINT fail_review_audit_for_test');
        $accepted = self::json($accept(), 200);
        self::assertSame(4, $ownerRoute ? $accepted['data']['version'] : $accepted['newVersion']);
        $audit = $this->admin->table('integration.events')->where('stream_key', 'tsk:task:'.$task)->where('revision', 4)
            ->orderBy('stream_seq')->get();
        self::assertSame(['tsk.task.status_changed', 'tsk.task.accepted', 'tsk.task.completed'], $audit->pluck('event_type')->all());
        self::assertSame([self::ACTOR], $audit->pluck('actor_id')->unique()->values()->all());
        self::assertSame([self::ROLE], $audit->pluck('active_role_id')->unique()->values()->all());
    }

    public function test_task_review_definer_reads_only_the_assigned_role_and_its_review_grants(): void
    {
        foreach (['tasks.task.accept', 'tsk.task.accept', 'tasks.task.edit'] as $permission) {
            $this->taskGrant($permission);
        }
        $otherRole = UuidV7::generate();
        $this->admin->transaction(function () use ($otherRole): void {
            $this->bindFixtureScope($this->admin);
            $this->insertAccessRole($otherRole, 'unassigned_reviewer', ['tasks.task.accept' => []]);
        });

        $scopes = [
            'assigned reviewer' => [],
            'other account' => ['flexcrm.account_id' => UuidV7::generate()],
            'other company' => ['flexcrm.company_id' => UuidV7::generate()],
            'invisible company' => ['flexcrm.visible_company_ids' => '{}'],
            'other actor' => ['flexcrm.actor_id' => UuidV7::generate()],
            'existing unassigned role' => ['flexcrm.active_role_id' => $otherRole],
        ];
        foreach ($scopes as $case => $changes) {
            $this->admin->transaction(function () use ($case, $changes): void {
                $this->bindFixtureScope($this->admin);
                foreach ($changes as $name => $value) {
                    $this->admin->selectOne('SELECT pg_catalog.set_config(?, ?, true)', [$name, $value], false);
                }
                $db = $this->admin->getPdo();
                $db->exec('SET LOCAL ROLE crm_core_owner');
                self::assertSame('crm_core_owner', $db->query('SELECT current_user')->fetchColumn());
                self::assertSame($changes === [] ? [self::ROLE] : [],
                    $db->query('SELECT id FROM access.roles')->fetchAll(PDO::FETCH_COLUMN), $case);
                self::assertSame($changes === [] ? ['tasks.task.accept', 'tsk.task.accept'] : [],
                    $db->query('SELECT permission_key FROM access.role_permissions ORDER BY permission_key COLLATE "C"')->fetchAll(PDO::FETCH_COLUMN), $case);
            });
        }
    }

    private function removeGrant(string $permission): void
    {
        $this->admin->transaction(function () use ($permission): void {
            $this->bindFixtureScope($this->admin);
            self::assertSame(1, $this->admin->table('access.role_permissions')->where([
                'account_id' => $this->accountId, 'role_id' => self::ROLE, 'permission_key' => $permission,
            ])->delete());
        });
    }

    public function test_unavailable_rule_effects_keep_delivery_retryable_before_reserving_a_run(): void
    {
        foreach (['tasks.task.create', 'tasks.task.transition', 'tsk.task.edit'] as $permission) {
            $this->taskGrant($permission);
        }
        $task = $this->createTask('Retry missing effect');
        self::json($this->accessRequest('POST', '/api/v1/tasks/'.$task.'/transition', ['targetStatus' => 'in_progress', 'expectedVersion' => 1]), 200);
        $rule = $this->admin->table('workflows.automation_rules')->insertGetId([
            'account_id' => $this->accountId, 'company_id' => $this->activeCompany, 'name' => 'Configured effect',
            'stage_id' => UuidV7::generate(), 'entity_type' => 'tasks.task', 'rule_kind' => 'stage_robots', 'trigger_event' => 'field_changed', 'created_by_user_id' => self::ACTOR,
        ]);
        $this->useWorkerRole();
        $delivery = $this->admin->table('integration.deliveries')->where('consumer_name', EntityUpdateConsumer::NAME);
        foreach ([
            ['delay_spec' => '{"mode":"delay","delay_seconds":30}'],
            ['delay_spec' => '{}', 'actions_spec' => '[{"robot_code":"unconfigured.robot"}]'],
            ['rule_kind' => 'stage_trigger', 'actions_spec' => '[]'],
        ] as $configuration) {
            $this->admin->table('workflows.automation_rules')->where('id', $rule)->update($configuration);
            $buffer = new BufferedOutput();
            self::assertSame(1, $this->consume($buffer));
            $result = json_decode($buffer->fetch(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([1, 0, 1, 0], [$result['claimedCount'], $result['ackedCount'], $result['failedCount'], $result['deadLetteredCount']]);
            self::assertSame(0, $this->admin->table('workflows.automation_runs')->count());
            $delivery->update(['available_at' => $this->admin->raw('clock_timestamp()')]);
        }
        $this->admin->table('workflows.automation_rules')->where('id', $rule)->update(['rule_kind' => 'stage_robots', 'actions_spec' => '[]']);
        $this->assertConsumed(1);
        self::assertSame('succeeded', $this->admin->table('workflows.automation_runs')->where('rule_id', $rule)->value('status'));
    }

    private function changeRelation(array $edge, ?string $historicalId): ?array
    {
        return $this->tenant(function () use ($edge, $historicalId): ?array {
            return $this->app->make(ScopedDatabasePort::class)->run(function () use ($edge, $historicalId): ?array {
                $relations = $this->app->make(EntityRelationRepository::class);
                $context = [
                    'account_id' => $this->accountId, 'company_id' => $this->activeCompany, 'actor_id' => self::ACTOR,
                    'active_role_id' => self::ROLE, 'operation_id' => UuidV7::generate(),
                    'traceparent' => '00-'.str_repeat('1', 32).'-'.str_repeat('2', 16).'-00',
                ];
                return $historicalId === null
                    ? $relations->link($edge, $context)
                    : $relations->unlink($this->activeCompany, $historicalId, $context);
            });
        }, company: $this->activeCompany);
    }

    private function useWorkerRole(): void
    {
        $this->app['config']->set([
            'database.connections.pgsql.username' => 'crm_core_worker',
            'database.connections.tenant_queue.password' => self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_WORKER'),
        ]);
        $this->admin->statement('GRANT CONNECT ON DATABASE "'.$this->database.'" TO crm_core_worker');
    }

    private function createTask(string $title): string
    {
        return self::json($this->accessRequest('POST', '/api/v1/tasks', ['title' => $title]), 201)['taskId'];
    }

    private function assertConsumed(int $expected): void
    {
        $buffer = new BufferedOutput();
        $status = $this->consume($buffer);
        $output = $buffer->fetch();
        self::assertSame(0, $status, $output.json_encode($this->admin->table('integration.deliveries')
            ->where('consumer_name', EntityUpdateConsumer::NAME)->whereNotNull('last_error_code')
            ->get(['last_error_code', 'last_error_detail']), JSON_THROW_ON_ERROR));
        $batch = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$expected, $expected, 0, 0], [$batch['claimedCount'], $batch['ackedCount'], $batch['deferredCount'], $batch['failedCount']]);
    }

    private function consume(BufferedOutput $buffer): int
    {
        return $this->app->make(Kernel::class)->call('crm:consume-entity-updates', [
            'account' => $this->accountId, 'company' => $this->activeCompany, 'actor' => self::ACTOR,
            'role' => self::ROLE, 'role-slug' => 'auditor',
        ], $buffer);
    }
}
