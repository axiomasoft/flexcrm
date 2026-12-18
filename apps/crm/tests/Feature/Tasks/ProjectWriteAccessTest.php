<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Tasks;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Projects\Application\Services\AclEpochDeltaPublisher;
use FlexCrm\Tests\CrmCore\Feature\Projects\ProjectScopeTestCase;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__).'/Projects/ProjectWireAdmissionTest.php';

#[Group('pg-integration')]
final class ProjectWriteAccessTest extends ProjectScopeTestCase
{
    public function test_channel_send_does_not_authorize_other_message_actions(): void
    {
        $id = $this->createProject()['id'];
        self::assertSame(1, $this->work()['published']);
        $base = ['projectId' => $id, 'resourceId' => $this->spaces['chat']];
        self::assertTrue($this->decision(['action' => 'project.channel.send'] + $base, 'messenger')['writable']);
        foreach (['edit', 'delete', 'react'] as $action) {
            $input = ['action' => 'project.channel.'.$action] + $base;
            self::assertFalse($this->decision($input, 'messenger')['writable']);
            self::assertSame(409, $this->send($this->signed($input + ['expectedEpoch' => 999], 'messenger'))->status);
        }
        $input = ['action' => 'project.channel.membership', 'targetActorId' => \FlexChassis\Kernel\Identifiers\UuidV7::generate(), 'targetRole' => 'participant'] + $base;
        self::assertFalse($this->decision($input, 'messenger')['writable']);
        self::assertSame(403, $this->send($this->signed($input, 'files'))->status);
    }

    public function test_incomplete_archive_blocks_mutations_until_all_three_owners_confirm_then_replays(): void
    {
        $id = $this->createProject()['id'];
        self::assertSame(1, $this->work()['published']);
        $scope = ['projectId' => $id, 'resourceId' => $this->spaces['drive']];
        $read = ['action' => 'project.drive.read'] + $scope;
        $chat = ['projectId' => $id, 'resourceId' => $this->spaces['chat']];
        $chatRead = ['action' => 'project.channel.read'] + $chat;
        $chatWrite = ['action' => 'project.channel.send'] + $chat;
        self::assertSame(403, $this->send($this->signed($chatRead, 'files'))->status);
        self::assertSame(404, $this->send($this->signed(['resourceId' => $this->spaces['drive']] + $chatRead, 'messenger'))->status);
        self::assertTrue($this->decision($chatRead, 'messenger')['readable']);
        $write = ['action' => 'project.drive.write'] + $scope;
        self::assertSame(['readable' => true, 'aclEpoch' => 1, 'projectVersion' => 1], $this->decision($read));
        self::assertSame(['writable' => true, 'aclEpoch' => 1, 'projectVersion' => 1], $this->decision($write));
        $task = ['title' => 'Project task', 'projectId' => $id];
        self::json($this->accessRequest('POST', '/api/v1/tasks', $task), 201);
        $sent = $this->sent;
        self::json($this->accessRequest('DELETE', self::PATH.'/'.$id), 409);
        self::json($this->accessRequest('PATCH', self::PATH.'/'.$id, [
            'code' => 'OTHER', 'status' => 'archived', 'expectedVersion' => 1,
        ]), 409);
        self::assertSame($sent, $this->sent);
        self::assertSame(0, $this->admin->table('projects.outbox_events')->where('event_type', 'project_write_fence')->count());
        self::json($this->accessRequest('POST', '/api/v1/tasks', ['title' => 'Still writable', 'projectId' => $id]), 201);
        $command = fn () => $this->accessRequest('PATCH', self::PATH.'/'.$id, ['status' => 'archived', 'expectedVersion' => 1],
            ['Idempotency-Key' => 'archive-project']);
        $this->failure = 'feed';
        self::json($command(), 503);
        self::assertSame('active', $this->admin->table('projects.projects')->where('id', $id)->value('status'));
        self::assertFalse($this->decision($write)['writable']);
        self::assertFalse($this->decision($chatRead, 'messenger')['readable']);
        self::assertFalse($this->decision($read)['readable']);
        self::json($this->accessRequest('POST', '/api/v1/tasks', $task), 403);
        self::json($this->accessRequest('POST', '/api/v1/tasks/tasks', ['title' => 'Project task', 'project_id' => $id]), 403);
        $this->admin->table('projects.outbox_events')->where('event_type', 'project_write_fence')->update(['available_at' => now()->subSecond()]);
        $this->failure = null;
        $response = $command();
        self::assertSame(204, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(204, $command()->getStatusCode());
        self::assertSame('archived', $this->admin->table('projects.projects')->where('id', $id)->value('status'));
        self::assertSame(['writable' => false, 'aclEpoch' => 2, 'projectVersion' => 2], $this->decision($write));
        self::json($this->accessRequest('POST', '/api/v1/tasks', $task), 403);
        self::assertSame(['readable' => true, 'aclEpoch' => 2, 'projectVersion' => 2], $this->decision($chatRead, 'messenger'));
        self::assertSame(['writable' => false, 'aclEpoch' => 2, 'projectVersion' => 2], $this->decision($chatWrite, 'messenger'));
        self::assertSame(409, $this->send($this->signed($chatRead + ['expectedEpoch' => 1], 'messenger'))->status);
        // A newer invalidation received before the signed reply must invalidate an older read snapshot.
        $this->tenant(function () use ($id): void {
            $this->app->make(AclEpochDeltaPublisher::class)->workspaceChanged(
                $this->accountId, $this->activeCompany, $id, UuidV7::generate(), 3, 3,
            );
        }, company: $this->activeCompany);
        self::assertSame(409, $this->send($this->signed($chatRead, 'messenger'))->status);
        foreach (['files', 'feed', 'messenger'] as $owner) {
            $calls = $this->sent[$owner.'.projects.fence'];
            self::assertCount(2, $calls);
            self::assertSame($calls[0], $calls[1]);
        }
    }
}
