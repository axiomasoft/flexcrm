<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Tasks;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use FlexCrm\Modules\Tasks\Tests\Integration\CanonicalTaskHttpTestCase;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__, 5).'/modules/crm/Tasks/tests/Integration/CanonicalCreateTaskHttpTest.php';

#[Group('pg-integration')]
final class RecordTaskResultTest extends CanonicalTaskHttpTestCase
{
    protected function taskFeatures(): array
    {
        return parent::taskFeatures() + ['tasks.processes.enabled' => true];
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['tasks.task.create', 'tasks.task.transition', 'tasks.task.edit', 'tasks.task.submit', 'tasks.task.view', 'tasks.task.accept', 'tasks.task.complete'] as $permission) {
            $this->taskGrant($permission);
        }
        $this->bindRevision();
    }

    private function bindRevision(): void
    {
        $this->admin->table('access.active_role_sessions')->where('active_role_id', self::ROLE)->update([
            'bound_role_revision' => $this->admin->table('access.roles')->where('id', self::ROLE)->value('role_revision'),
        ]);
    }

    private function openTask(bool $requiresAcceptance = true): string
    {
        $task = self::json($this->accessRequest('POST', '/api/v1/tasks', [
            'title' => 'Review required', 'requiresAcceptance' => $requiresAcceptance,
        ]), 201)['taskId'];
        return '/api/v1/tasks/'.$task;
    }

    private function task(bool $requiresAcceptance = true): string
    {
        $path = $this->openTask($requiresAcceptance);
        self::assertSame(2, self::json($this->accessRequest('POST', $path.'/transition', [
            'targetStatus' => 'in_progress', 'expectedVersion' => 1,
        ]), 200)['newVersion']);

        return $path;
    }

    private function history(string $path, string $query = ''): array
    {
        return self::json($this->accessRequest('GET', $path.'/result-attempts'.$query, raw: ''), 200);
    }

    public function test_lost_reply_replays_one_attempt_and_event_before_the_version_check(): void
    {
        $path = $this->task();
        $id = basename($path);
        $detail = self::json($this->accessRequest('GET', '/api/v1/tasks/tasks/'.$id, raw: ''), 200)['data'];
        self::assertContains('submit', $detail['actions']);
        self::assertSame(['count' => 0], $detail['attemptsSummary']);
        self::assertContains('timer_start', $detail['actions']);
        self::assertSame($id, $detail['id']);
        $source = [
            'company_id' => $this->activeCompany, 'task_id' => $id, 'kind' => 'message', 'source_space' => 'messenger',
            'container_id' => UuidV7::generate(), 'item_id' => UuidV7::generate(), 'operation_id' => UuidV7::generate(),
            'creator_id' => self::ACTOR,
        ];
        $this->admin->table('tasks.task_origins')->insert($source);
        $writes = [];
        $this->app['events']->listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$writes): void {
            if ($query->connectionName === 'tenant'
                && preg_match('/insert into "tasks"\."result_attempts"|integration.store_operation_v1|publish_(?:ordered_)?event_v1/i', $query->sql, $match)) {
                $writes[$match[0]][] = $query->connection->getPdo()->query('SELECT pg_current_xact_id()::text')->fetchColumn();
            }
        });

        $body = ['version' => 2, 'result' => ['text' => 'First draft']];
        $headers = ['Idempotency-Key' => UuidV7::generate()];
        // The client loses the committed response and still holds version 2.
        self::assertSame(200, $this->accessRequest('POST', $path.'/submit', $body, $headers)->getStatusCode());
        $receipt = self::json($this->accessRequest('POST', $path.'/submit', array_reverse($body, true), $headers), 200);
        self::assertSame(1, $receipt['data']['attemptNo']);
        self::assertSame(3, $receipt['data']['version']);
        self::assertSame('pending', $receipt['data']['reviewState']);
        self::assertGreaterThanOrEqual(3, count($writes));
        self::assertCount(1, array_unique(array_merge(...array_values($writes))));
        $this->accessProblem($this->accessRequest('POST', $path.'/submit', [
            'version' => 2, 'result' => ['text' => 'Changed'],
        ], $headers), 409, 'idempotency_conflict');
        $this->accessProblem($this->accessRequest('POST', $path.'/submit', $body), 409, 'stale_version');
        self::assertCount(1, $this->history($path)['items']);
        $event = $this->admin->table('integration.events')->where('stream_key', 'tsk:task:'.$id)
            ->where('event_type', 'task.result.submitted')->sole();
        self::assertSame(1, json_decode($event->payload_jcs, true, flags: JSON_THROW_ON_ERROR)['attempt_no']);
        self::assertStringNotContainsString('First draft', $event->payload_jcs);
        self::assertTrue($this->admin->table('tasks.task_origins')->where($source)->exists());
        self::assertTrue($this->admin->table(TaskTable::Tasks->qualified($this->admin))->where('id', $id)->value('requires_acceptance'));
    }

    public function test_resubmission_keeps_the_first_decision_and_rejects_an_old_window(): void
    {
        $path = $this->task();
        self::json($this->accessRequest('POST', $path.'/submit', ['version' => 2, 'result' => ['text' => 'Draft']]), 200);
        $reject = ['version' => 3, 'attemptNo' => 1, 'rejectReason' => 'Add the totals'];
        self::json($this->accessRequest('POST', $path.'/reject', ['rejectReason' => ' '] + $reject), 422);
        self::json($this->accessRequest('POST', $path.'/reject', $reject), 200);
        $first = $this->history($path)['items'][0];
        self::assertSame('returned', $first['reviewState']);
        self::assertSame('Add the totals', $first['reason']);
        self::assertSame('Draft', $first['result']['text']);
        self::json($this->accessRequest('POST', $path.'/submit', ['version' => 4, 'result' => ['url' => 'https://example.test/totals']]), 200);
        $this->accessProblem($this->accessRequest('POST', $path.'/accept', ['version' => 5, 'attemptNo' => 1]), 409, 'stale_version');
        $cursor = $this->history($path, '?limit=1')['nextCursor'];
        self::assertIsString($cursor);
        $accept = ['version' => 5, 'attemptNo' => 2];
        $headers = ['Idempotency-Key' => UuidV7::generate()];
        $receipt = self::json($this->accessRequest('POST', $path.'/accept', $accept, $headers), 200);
        self::assertSame('done', $receipt['data']['status']);
        self::assertEquals($receipt, self::json($this->accessRequest('POST', $path.'/accept', $accept, $headers), 200));
        $this->accessProblem($this->accessRequest('GET', $path.'/result-attempts?limit=1&cursor='.rawurlencode($cursor), raw: ''), 422, 'invalid_cursor');
        $page = $this->history($path, '?limit=1');
        self::assertSame('accepted', $page['items'][0]['reviewState']);
        self::assertSame(2, $page['items'][0]['attemptNo']);
        self::assertSame([$first], $this->history($path, '?limit=1&cursor='.rawurlencode($page['nextCursor']))['items']);
        self::assertCount(2, $this->history($path)['items']);
    }

    public function test_invalid_results_do_not_consume_a_task_version_or_create_history(): void
    {
        $path = $this->task();
        foreach ([
            null, [], ['text' => '   '], ['text' => str_repeat('я', 8193)], ['url' => 'http://example.test/'],
            ['url' => 'https://user:pass@example.test/'], ['text' => 'Draft', 'url' => 'https://example.test/'],
            ['refs' => []], ['files' => []], ['files' => [['nodeId' => UuidV7::generate()]]],
            ['text' => 'Draft', 'actorId' => self::ACTOR],
        ] as $result) {
            self::json($this->accessRequest('POST', $path.'/submit', ['version' => 2, 'result' => $result]), 422);
        }
        self::assertSame([], $this->history($path)['items']);
        self::json($this->accessRequest('POST', $path.'/submit', ['version' => 2, 'result' => ['text' => 'Ready']]), 200);
        self::assertSame(1, $this->history($path)['items'][0]['attemptNo']);
    }

    public function test_an_invalid_status_transition_rolls_back_the_new_attempt_and_event(): void
    {
        $path = $this->task();
        self::json($this->accessRequest('POST', $path.'/cancel', ['version' => 2]), 200);
        self::json($this->accessRequest('POST', $path.'/submit', ['version' => 3, 'result' => ['text' => 'Too late']]), 409);
        self::assertSame([], $this->history($path)['items']);
        self::assertFalse($this->admin->table('integration.events')->where('stream_key', 'tsk:task:'.basename($path))
            ->where('event_type', 'task.result.submitted')->exists());
    }

    public function test_cancel_closes_the_pending_attempt_for_both_client_generations(): void
    {
        $legacy = $this->task();
        self::json($this->accessRequest('POST', $legacy.'/submit', ['version' => 2]), 200);
        self::assertSame([], $this->history($legacy)['items']);
        foreach ([[], ['attemptNo' => 1, 'confirmCancelPending' => true]] as $extra) {
            $path = $this->task();
            self::json($this->accessRequest('POST', $path.'/submit', ['version' => 2, 'result' => ['text' => 'Draft']]), 200);
            self::json($this->accessRequest('POST', $path.'/cancel', ['version' => 3, 'attemptNo' => 1]), 422);
            $body = ['version' => 3] + $extra;
            $headers = ['Idempotency-Key' => UuidV7::generate()];
            $cancel = self::json($this->accessRequest('POST', $path.'/cancel', $body, $headers), 200);
            self::assertEquals($cancel, self::json($this->accessRequest('POST', $path.'/cancel', $body, $headers), 200));
            $attempt = $this->history($path)['items'][0];
            self::assertSame('cancelled', $attempt['reviewState']);
            self::assertSame(2, $attempt['version']);
            self::assertSame('Draft', $attempt['result']['text']);
        }
    }

    public function test_hidden_results_and_revocation_apply_to_previously_submitted_attempts(): void
    {
        $path = $this->task();
        $body = ['version' => 2, 'result' => ['text' => 'Private notes']];
        $headers = ['Idempotency-Key' => UuidV7::generate()];
        self::json($this->accessRequest('POST', $path.'/submit', $body, $headers), 200);
        $this->taskGrant('tasks.task.view', ['default_mode' => 'read_only', 'explicit_deny' => ['result', 'reason']]);
        $this->revoke(['tasks.task.edit', 'tasks.task.accept', 'tasks.task.submit']);
        $row = $this->history($path)['items'][0];
        self::assertArrayNotHasKey('result', $row);
        self::assertArrayNotHasKey('reason', $row);
        self::json($this->accessRequest('POST', $path.'/accept', ['version' => 3, 'attemptNo' => 1]), 403);
        self::json($this->accessRequest('POST', $path.'/submit', $body, $headers), 403);
        $this->revoke(['tasks.task.view']);
        self::json($this->accessRequest('GET', $path.'/result-attempts', raw: ''), 403);
    }

    public function test_typed_and_workspace_transitions_close_pending_atomically(): void
    {
        $path = $this->task();
        $id = basename($path);
        self::json($this->accessRequest('POST', $path.'/submit', ['version' => 2, 'result' => ['text' => 'Private draft']]), 200);
        $body = ['targetStatus' => 'in_progress', 'expectedVersion' => 3, 'reason' => 'Private correction'];
        $key = ['Idempotency-Key' => UuidV7::generate()];
        self::json($this->accessRequest('POST', $path.'/transition', ['expectedVersion' => 2] + $body), 409);
        self::assertSame('pending', $this->history($path)['items'][0]['reviewState']);
        $rejected = self::json($this->accessRequest('POST', $path.'/transition', $body, $key), 200);
        self::assertSame(4, $rejected['newVersion']);
        self::assertEquals($rejected, self::json($this->accessRequest('POST', $path.'/transition', $body, $key), 200));
        self::assertSame('Private correction', $this->history($path)['items'][0]['reason']);
        self::json($this->accessRequest('POST', $path.'/submit', ['version' => 4, 'result' => ['text' => 'Second draft']]), 200);
        $workspace = ['id' => $id, 'version' => 5, 'action' => 'cancel'];
        $headers = ['Idempotency-Key' => UuidV7::generate(), 'FlexCrm-Company-Id' => $this->activeCompany, 'FlexCrm-Active-Role' => self::ROLE];
        $uri = '/api/v1/ui/workspace/transition';
        // The compatibility workspace route is local-only; register its actual controller and middleware in this isolated HTTP fixture.
        $this->app['router']->post($uri, \App\Workspace\WorkspaceController::class)
            ->defaults('action', 'transition')->middleware(['api', \FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgHttpBoundary::class, 'throttle:api-write']);
        self::json($this->accessRequest('POST', $uri, ['version' => 4] + $workspace, $headers), 409);
        self::assertSame('pending', $this->history($path)['items'][0]['reviewState']);
        $headers['Idempotency-Key'] = UuidV7::generate();
        self::assertSame(['ok' => true], self::json($this->accessRequest('POST', $uri, $workspace, $headers), 200));
        self::assertSame(['ok' => true], self::json($this->accessRequest('POST', $uri, $workspace, $headers), 200));
        self::assertSame(['cancelled', 'returned'], array_column($this->history($path)['items'], 'reviewState'));
        $events = $this->admin->table('integration.events')->where('stream_key', 'tsk:task:'.$id)->where('event_type', 'like', 'task.result.%')->get();
        self::assertSame(4, $events->count());
        foreach ($events as $event) {
            $payload = json_decode($event->payload_jcs, true, flags: JSON_THROW_ON_ERROR);
            self::assertEqualsCanonicalizing(['company_id', 'task_id', 'attempt_no', 'review_state', 'version'], array_keys($payload));
            self::assertEqualsCanonicalizing(['crm', 'comms'], $this->admin->table('integration.deliveries')
                ->where('event_id', $event->event_id)->pluck('consumer_name')->all());
        }
        $legacy = $this->admin->table('integration.events')->where('stream_key', 'tasks.task:'.$id)
            ->where('event_type', 'tasks.task.status_changed.v1')->get();
        foreach ($legacy as $event) {
            self::assertStringNotContainsString('Private correction', $event->payload_jcs);
        }
    }

    public function test_submit_and_review_use_current_field_permissions(): void
    {
        $path = $this->task();
        $this->taskGrant('tasks.task.submit', ['default_mode' => 'hidden', 'fields' => [
            'result' => ['mode' => 'read_write'], 'result.text' => ['mode' => 'read_write'],
        ]]);
        $this->bindRevision();
        $detail = fn (): array => self::json($this->accessRequest('GET', '/api/v1/tasks/tasks/'.basename($path), raw: ''), 200)['data'];
        self::assertSame(['text'], $detail()['resultFormats']);
        self::assertContains('submit', $detail()['actions']);
        $this->taskGrant('tasks.task.view', ['default_mode' => 'read_only', 'explicit_deny' => ['resultFormats']]);
        $this->bindRevision();
        $hidden = $detail();
        self::assertArrayNotHasKey('resultFormats', $hidden);
        self::assertNotContains('submit', $hidden['actions']);
        $this->taskGrant('tasks.task.view', ['default_mode' => 'read_only']);
        $this->bindRevision();
        self::json($this->accessRequest('POST', $path.'/submit', ['version' => 2, 'result' => ['url' => 'https://example.test/']]), 403);
        self::assertSame([], $this->history($path)['items']);
        self::json($this->accessRequest('POST', $path.'/submit', ['version' => 2, 'result' => ['text' => 'Ready']]), 200);
        $this->taskGrant('tasks.task.accept', ['default_mode' => 'hidden']);
        $this->bindRevision();
        self::json($this->accessRequest('POST', $path.'/reject', ['version' => 3, 'attemptNo' => 1, 'rejectReason' => 'Private correction']), 403);
        $typed = ['targetStatus' => 'in_progress', 'expectedVersion' => 3, 'reason' => 'Private correction'];
        self::json($this->accessRequest('POST', $path.'/transition', $typed), 403);
        $this->taskGrant('tasks.task.accept');
        $this->taskGrant('tasks.task.transition', ['default_mode' => 'read_write', 'explicit_deny' => ['reject_reason']]);
        $this->bindRevision();
        self::json($this->accessRequest('POST', $path.'/transition', $typed), 403);
        self::assertSame('pending', $this->history($path)['items'][0]['reviewState']);
        self::assertFalse($this->admin->table('integration.events')->where('stream_key', 'tsk:task:'.basename($path))
            ->where('event_type', 'task.result.returned')->exists());
        self::json($this->accessRequest('POST', $path.'/accept', ['version' => 3, 'attemptNo' => 1]), 200);
    }

    public function test_task_timer_commands_and_detail_report_the_same_active_interval(): void
    {
        $path = $this->task();
        $id = basename($path);
        $detail = fn (): array => self::json($this->accessRequest('GET', '/api/v1/tasks/tasks/'.$id, raw: ''), 200)['data'];
        self::assertContains('timer_start', $detail()['actions']);
        self::assertNull($detail()['activeTimer']);
        $first = self::json($this->accessRequest('POST', $path.'/timers/start', ['autoStopPrevious' => false]), 201)['data'];
        self::assertSame($id, $first['task_id']);
        $active = $detail();
        self::assertContains('timer_stop', $active['actions']);
        self::assertNotContains('timer_start', $active['actions']);
        self::assertSame($id, $active['activeTimer']['task_id']);
        self::assertSame($first['started_at'], $active['activeTimer']['started_at']);
        self::json($this->accessRequest('POST', $path.'/timers/start', ['autoStopPrevious' => false]), 409);
        self::assertSame($active['activeTimer'], $detail()['activeTimer']);
        $stopped = self::json($this->accessRequest('POST', $path.'/timers/stop'), 201)['data'];
        self::assertGreaterThanOrEqual(1, $stopped['duration_seconds']);
        self::assertNull($detail()['activeTimer']);
        self::assertContains('timer_start', $detail()['actions']);
        self::assertSame(1, $this->admin->table('tasks.time_logs')->where('task_id', $id)->count());
        $this->revoke(['tasks.task.edit']);
        self::json($this->accessRequest('POST', $path.'/timers/start', ['autoStopPrevious' => false]), 403);
        self::json($this->accessRequest('POST', $path.'/timers/stop'), 403);
        self::assertArrayNotHasKey('activeTimer', $detail());
        self::assertSame(1, $this->admin->table('tasks.time_logs')->where('task_id', $id)->count());
    }

    public function test_ordinary_commands_replay_before_version_check_and_complete_requires_checklist(): void
    {
        $path = $this->openTask(false);
        $other = $this->openTask(false);
        $id = basename($path);
        $version = 1;
        foreach (['start' => 'in_progress', 'pause' => 'waiting', 'resume' => 'in_progress'] as $action => $state) {
            $key = ['Idempotency-Key' => UuidV7::generate()];
            $body = ['version' => $version];
            $first = self::json($this->accessRequest('POST', $path.'/'.$action, $body, $key), 200);
            self::assertSame($state, $first['data']['status']);
            self::assertSame($version + 1, $first['data']['version']);
            self::assertEquals($first, self::json($this->accessRequest('POST', $path.'/'.$action, $body, $key), 200));
            $this->accessProblem($this->accessRequest('POST', $other.'/'.$action, $body, $key), 409, 'idempotency_conflict');
            ++$version;
        }
        $before = $this->admin->table('integration.events')->where('stream_key', 'tsk:task:'.$id)
            ->where('event_type', 'tsk.task.status_changed');
        self::assertSame(3, (clone $before)->count());
        $item = UuidV7::generate();
        $this->admin->table('tasks.checklist_items')->insert([
            'id' => $item, 'company_id' => $this->activeCompany, 'task_id' => $id,
            'title' => 'Mandatory check', 'is_mandatory' => true,
        ]);
        $key = ['Idempotency-Key' => UuidV7::generate()];
        self::json($this->accessRequest('POST', $path.'/complete', ['version' => $version], $key), 422);
        self::assertSame(3, (clone $before)->count());
        self::assertSame($version, $this->admin->table(TaskTable::Tasks->qualified($this->admin))->where('id', $id)->value('version'));
        $this->admin->table('tasks.checklist_items')->where('id', $item)->update(['is_completed' => true, 'completed_by_user_id' => self::ACTOR, 'completed_at' => now()]);
        $complete = self::json($this->accessRequest('POST', $path.'/complete', ['version' => $version], $key), 200);
        self::assertSame('done', $complete['data']['status']);
        self::assertSame($version + 1, $complete['data']['version']);
        self::assertEquals($complete, self::json($this->accessRequest('POST', $path.'/complete', ['version' => $version], $key), 200));
        self::assertSame(4, (clone $before)->count());
        self::assertSame([], $this->history($path)['items']);
    }

    public function test_legacy_non_review_reason_remains_optional_without_result_attempt(): void
    {
        $path = $this->openTask(false);
        $id = basename($path);
        $result = self::json($this->accessRequest('POST', $path.'/transition', [
            'targetStatus' => 'in_progress', 'expectedVersion' => 1, 'reason' => 'Legacy start note',
        ]), 200);
        self::assertSame(2, $result['newVersion']);
        $event = $this->admin->table('integration.events')->where('stream_key', 'tasks.task:'.$id)
            ->where('event_type', 'tasks.task.status_changed.v1')->sole();
        self::assertSame('Legacy start note', json_decode($event->payload_jcs, true, flags: JSON_THROW_ON_ERROR)['reason']);
        self::assertSame([], $this->history($path)['items']);
    }

    private function revoke(array $permissions): void
    {
        $this->admin->transaction(function () use ($permissions): void {
            $this->bindFixtureScope($this->admin);
            $this->admin->table('access.role_permissions')->where('role_id', self::ROLE)->whereIn('permission_key', $permissions)->delete();
        });
        $this->bindRevision();
    }
}
