<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Tasks;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\AttachResultRevisionRepository;
use FlexCrm\Modules\Tasks\Tests\Integration\CanonicalTaskHttpTestCase;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__, 5).'/modules/crm/Tasks/tests/Integration/CanonicalCreateTaskHttpTest.php';

#[Group('pg-integration')]
final class AttachResultRevisionTest extends CanonicalTaskHttpTestCase
{
    protected function taskFeatures(): array
    {
        return parent::taskFeatures() + ['tasks.processes.enabled' => true];
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['tasks.task.create', 'tasks.task.transition', 'tasks.task.edit', 'tasks.task.submit', 'tasks.task.view'] as $permission) {
            $this->taskGrant($permission);
        }
        $this->admin->table('access.active_role_sessions')->where('active_role_id', self::ROLE)->update([
            'bound_role_revision' => $this->admin->table('access.roles')->where('id', self::ROLE)->value('role_revision'),
        ]);
    }

    public function testMalformedFileResultsDoNotCreateAttemptOrIntent(): void
    {
        $id = self::json($this->accessRequest('POST', '/api/v1/tasks', ['title' => 'Revision result', 'requiresAcceptance' => true]), 201)['taskId'];
        $path = '/api/v1/tasks/'.$id;
        self::json($this->accessRequest('POST', $path.'/transition', ['targetStatus' => 'in_progress', 'expectedVersion' => 1]), 200);
        $node = UuidV7::generate();
        $revision = UuidV7::generate();
        $valid = ['nodeId' => $node, 'revisionId' => $revision];
        foreach ([['files' => []], ['files' => [$valid, $valid]], ['files' => [['nodeId' => $node]]],
            ['files' => [$valid + ['revisionKind' => 'file']]], ['text' => 'wrong', 'files' => [$valid]]] as $result) {
            self::json($this->accessRequest('POST', $path.'/submit', ['version' => 2, 'result' => $result],
                ['Idempotency-Key' => UuidV7::generate()]), 422);
        }
        self::assertSame(0, $this->admin->table('tasks.result_attempts')->where('task_id', $id)->count());
        self::assertSame(0, $this->admin->table('tasks.result_files')->where('node_id', $node)->count());
        self::assertSame(2, self::json($this->accessRequest('GET', '/api/v1/tasks/tasks/'.$id, raw: ''), 200)['data']['version']);
        self::assertNotSame(AttachResultRevisionRepository::stepKey(AttachResultRevisionRepository::PREPARE, $node),
            AttachResultRevisionRepository::stepKey(AttachResultRevisionRepository::CONFIRM, $node));
    }

    public function testStoredRevisionResultUsesAttemptHistoryAndImmutableComposition(): void
    {
        $id = self::json($this->accessRequest('POST', '/api/v1/tasks', ['title' => 'Historical revision', 'requiresAcceptance' => true]), 201)['taskId'];
        $attempt = UuidV7::generate();
        $node = UuidV7::generate();
        $revision = UuidV7::generate();
        // Historical migration fixture: one already retained result, committed atomically.
        $this->admin->transaction(function () use ($id, $attempt, $node, $revision): void {
            $this->admin->table('tasks.result_attempts')->insert([
                'company_id' => $this->activeCompany, 'id' => $attempt, 'task_id' => $id,
                'attempt_no' => 1, 'submitted_by' => self::ACTOR, 'operation_id' => UuidV7::generate(),
            ]);
            $this->admin->table('tasks.result_files')->insert([
                'company_id' => $this->activeCompany, 'attempt_id' => $attempt, 'node_id' => $node,
                'revision_kind' => 'document', 'revision_id' => $revision, 'ordinal' => 1,
            ]);
        });
        $result = self::json($this->accessRequest('GET', '/api/v1/tasks/'.$id.'/result-attempts', raw: ''), 200)['items'][0]['result'];
        self::assertSame(['files' => [['nodeId' => $node, 'revisionKind' => 'document', 'revisionId' => $revision]]], $result);
        self::assertSame(1, $this->admin->table('tasks.result_files')->where('attempt_id', $attempt)->count());
    }
}
