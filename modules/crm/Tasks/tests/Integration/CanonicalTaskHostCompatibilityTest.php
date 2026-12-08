<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use LogicException;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/CanonicalCreateTaskHttpTest.php';

#[Group('pg-integration')]
final class CanonicalTaskHostCompatibilityTest extends CanonicalTaskHttpTestCase
{
    protected function taskFeatures(): array
    {
        return parent::taskFeatures() + ['tasks.processes.enabled' => true];
    }

    public function test_existing_create_route_keeps_its_request_and_response_contract(): void
    {
        $this->taskGrant('tsk.task.create');
        $body = self::json($this->accessRequest('POST', '/api/v1/tasks/tasks', ['title' => 'Legacy request']), 201);
        $id = $body['data']['id'];
        self::assertSame(['data' => ['id' => $id, 'version' => 1]], $body);
        self::assertSame('Legacy request', $this->admin->table('tasks.tasks')->where('id', $id)->value('title'));
    }

    public function test_both_routes_honor_the_recorded_grant_and_deny_conflicting_policies(): void
    {
        $restricted = ['default_mode' => 'read_write', 'fields' => ['estimated_seconds' => ['mode' => 'hidden']]];
        $this->taskGrant('tsk.task.create', $restricted);
        $canonical = self::json($this->accessRequest('POST', '/api/v1/tasks', ['title' => 'Historical grant'],
            ['Idempotency-Key' => 'historical-grant']), 201);
        self::assertArrayNotHasKey('estimatedSeconds', $canonical);

        $this->taskGrant('tasks.task.create');
        self::json($this->accessRequest('POST', '/api/v1/tasks', ['title' => 'Conflict'],
            ['Idempotency-Key' => 'conflicting-grant']), 403);
        self::json($this->accessRequest('POST', '/api/v1/tasks/tasks', ['title' => 'Conflict']), 403);
        self::assertSame(0, $this->admin->table('tasks.tasks')->where('title', 'Conflict')->count());

        $this->admin->transaction(function (): void {
            $this->bindFixtureScope($this->admin);
            $removed = $this->admin->table('access.role_permissions')->where([
                'account_id' => $this->accountId, 'role_id' => self::ROLE, 'permission_key' => 'tsk.task.create',
            ])->delete();
            self::assertSame(1, $removed);
        });
        $legacy = self::json($this->accessRequest('POST', '/api/v1/tasks/tasks', ['title' => 'Current grant']), 201);
        self::assertSame(1, $legacy['data']['version']);
    }

    public function test_table_resolution_follows_the_physical_relation_on_the_admitted_database(): void
    {
        self::assertSame('tasks.tasks', TaskTable::Tasks->qualified($this->admin));
        $this->admin->beginTransaction();
        try {
            $this->admin->statement('ALTER VIEW tasks.tsk_tasks RENAME TO sdk_compatibility_view');
            $this->admin->statement('ALTER TABLE tasks.tasks RENAME TO tsk_tasks');
            self::assertSame('tasks.tsk_tasks', TaskTable::Tasks->qualified($this->admin));
            $this->admin->statement('ALTER TABLE tasks.tsk_tasks RENAME TO sdk_physical_table');
            $this->admin->statement('ALTER VIEW tasks.sdk_compatibility_view RENAME TO tsk_tasks');
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('Missing physical Tasks table for tasks.');
            TaskTable::Tasks->qualified($this->admin);
        } finally {
            $this->admin->rollBack();
        }
    }
}
