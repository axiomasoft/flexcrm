<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Projects;

use App\Operations\CrmOperationIntentDispatcher;
use App\Workspace\WorkspaceController;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireTransportException;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Infrastructure\Outbox\InitialFilesDirectoryPublisher;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Modules\Projects\Application\Services\AclEpochDeltaPublisher;
use FlexCrm\Modules\Projects\Application\Workspace\ProjectDirectory;
use FlexCrm\Modules\Projects\Infrastructure\Outbox\ProjectOutboxWorker;
use FlexCrm\Modules\Projects\Infrastructure\Persistence\PgProjectRepository;
use FlexCrm\Modules\Projects\Infrastructure\Wire\ProjectsWireAdmission;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use FlexCrm\Modules\Tasks\Tests\Integration\CanonicalTaskHttpTestCase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__, 5).'/modules/crm/Tasks/tests/Integration/CanonicalCreateTaskHttpTest.php';

abstract class ProjectHttpTestCase extends CanonicalTaskHttpTestCase
{
    protected const string PATH = '/api/v1/tasks/projects';
    protected array $sent = [];
    protected ?string $failure = null;
    protected array $spaces;

    protected function taskFeatures(): array
    {
        return parent::taskFeatures() + ['tasks.processes.enabled' => true, 'projects.core.enabled' => true];
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['tasks.project.manage', 'projects.member.manage', 'projects.project.view', 'tsk.task.create', 'tasks.task.create'] as $permission) {
            $this->taskGrant($permission);
        }
        // Grants advance the role revision. Admit the test session only against the final revision.
        $this->admin->table('access.active_role_sessions')->where('active_role_id', self::ROLE)->update([
            'bound_role_revision' => $this->admin->table('access.roles')->where('id', self::ROLE)->value('role_revision'),
        ]);
        $this->spaces = ['drive' => UuidV7::generate(), 'root' => UuidV7::generate(), 'chat' => UuidV7::generate(), 'feed' => UuidV7::generate()];
        $transport = new class($this->reply(...)) implements WireTransportInterface {
            public function __construct(private \Closure $reply) {}

            public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
            {
                return ($this->reply)($request, $audienceCell);
            }
        };
        $crm = $this->protocol('crm');
        $this->app->instance(WireProtocol::class, $crm);
        $this->app->instance(ProjectsWireAdmission::CLIENT, new WireClient($crm, $transport, $this->app['db']->getConnections(...)));
    }

    protected function protocol(string $cell): WireProtocol
    {
        return new WireProtocol(new WireHeaderConfig('FlexCrm', $cell, ['central', 'crm', 'messenger', 'feed', 'files', 'ai'],
            'central', signatureSuffix: 'Context-Sig', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode'),
            new WireFixture(), nonceStore: new InMemoryRingNonceStore());
    }

    private function reply(WireRequest $request, string $cell): WireResponse
    {
        foreach ($this->app['db']->getConnections() as $connection) {
            Assert::assertSame(0, $connection->transactionLevel());
        }
        $peer = $this->protocol($cell);
        $fence = str_ends_with($request->path, '/projects/fence');
        $operation = $fence ? $cell.'.projects.fence' : match ($cell) {
            'files' => 'files.drives.ensure_entity_drive', 'messenger' => 'messenger.spaces.ensure_project_space',
            'feed' => 'feed.groups.ensure_project_group',
        };
        $call = $peer->verifyRequest($request, new WireOperation($operation, 'POST', $request->path));
        self::assertSame(self::ROLE, $call->context->activeRoleId);
        self::assertSame($this->activeCompany, $call->context->scopeId);
        self::assertSame(self::ACTOR, $call->context->actorId);
        self::assertSame($call->operationId, $call->idempotencyKey);
        $this->sent[$operation][] = [$call->operationId, $call->inputHash->value];
        $body = $call->payload();
        if ($cell === 'files' && $this->failure === 'lost') {
            throw WireTransportException::timeout();
        }
        if ($cell === 'messenger' && in_array($this->failure, ['busy', 'conflict'], true)) {
            $problem = new WireError('project_'.$this->failure, 409, 'Project conflict.', $this->failure === 'busy');

            return $peer->response($call, $peer->failure($problem, $call->traceparent));
        }
        if ($cell === 'files' && $this->failure === 'takeover') {
            $this->admin->table('projects.outbox_events')->where('project_id', $body->entity_id)
                ->update(['lease_token' => UuidV7::generate(), 'fencing_token' => 2]);
        }
        if ($cell === 'feed' && $this->failure === 'superseded') {
            $this->admin->table('projects.outbox_events')->where('project_id', $body->projectId)->increment('fencing_token');
        }
        if ($cell === 'feed' && $this->failure === 'lease') {
            $this->admin->table('projects.outbox_events')->where('project_id', $body->projectId)
                ->update(['lease_expires_at' => now()->subSecond()]);
        }
        $result = $fence ? ['projectId' => $body->projectId, 'resourceId' => $body->resourceId,
            'operationId' => $body->operationId, 'appliedEpoch' => $body->nextEpoch] : match ($cell) {
            'files' => ['drive_id' => $this->spaces['drive'], 'root_node_id' => $this->spaces['root']],
            'messenger' => ['projectId' => $body->projectId, 'channelId' => $this->spaces['chat'], 'created' => false],
            'feed' => ['projectId' => $body->projectId, 'groupId' => $this->spaces['feed'], 'created' => false],
        };
        if ($cell === $this->failure) {
            unset($result['drive_id'], $result['channelId'], $result['groupId'], $result['appliedEpoch']);
        }

        return $peer->response($call, WireResult::applied((object) $result));
    }

    protected function createProject(string $key = 'new-project', string $name = 'Workspace'): array
    {
        return self::json($this->accessRequest('POST', self::PATH, ['code' => 'HELLO', 'name' => $name],
            ['Idempotency-Key' => $key]), 201)['data'];
    }

    protected function work(): array
    {
        return $this->tenant(function () {
            $scope = $this->app->make(ScopedDatabasePort::class);
            $db = $scope->run($scope->connection(...));

            return $this->app->make(ProjectOutboxWorker::class)->processBatch($db, 'test');
        }, company: $this->activeCompany);
    }
}

#[Group('pg-integration')]
final class ProjectWorkspaceTest extends ProjectHttpTestCase
{
    public function test_create_replay_and_reconcile_lost_or_incomplete_receipts(): void
    {
        $created = $this->createProject();
        $id = $created['id'];
        self::assertSame($created, $this->createProject());
        self::json($this->accessRequest('POST', self::PATH, ['code' => 'HELLO', 'name' => 'Other'],
            ['Idempotency-Key' => 'new-project']), 409);
        self::assertSame(1, $this->admin->table('projects.outbox_events')->where('project_id', $id)->count());
        $event = $this->admin->table('projects.outbox_events')->where('project_id', $id)->where('event_type', 'ensure_project_spaces');
        foreach (['lost', 'files', 'messenger', 'feed'] as $failure) {
            $this->failure = $failure;
            self::assertSame(1, $this->work()['uncertain']);
            $read = self::json($this->accessRequest('GET', self::PATH.'/'.$id), 200)['data'];
            self::assertSame('degraded', $read['provisioning_state']);
            self::assertArrayNotHasKey('chat_space_id', $read);
            self::assertSame('uncertain', (clone $event)->value('state'));
            $retry = ['retryOperationId' => $created['operation_id'], 'expectedVersion' => 1];
            $key = ['Idempotency-Key' => 'retry-'.$failure];
            self::assertSame(204, $this->accessRequest('PATCH', self::PATH.'/'.$id, $retry, $key)->getStatusCode());
            self::assertSame(204, $this->accessRequest('PATCH', self::PATH.'/'.$id, $retry, $key)->getStatusCode());
        }
        $this->failure = null;
        self::assertSame(1, $this->work()['published']);
        self::assertSame('published', (clone $event)->value('state'));
        self::assertCount(5, $this->sent['files.drives.ensure_entity_drive']);
        self::assertCount(1, array_unique($this->sent['files.drives.ensure_entity_drive'], SORT_REGULAR));
        $read = self::json($this->accessRequest('GET', self::PATH.'/'.$id), 200)['data'];
        self::assertSame('ready', $read['provisioning_state']);
        self::assertSame($this->spaces['drive'], $read['drive_id']);
        self::assertSame($this->spaces['chat'], $read['chat_space_id']);
        self::assertSame($this->spaces['feed'], $read['feed_group_id']);
        self::assertSame($created['operation_id'], $read['operation_id']);
    }

    public function test_registered_queue_worker_delegates_the_intent_actor_and_denies_an_invalidated_session(): void
    {
        $this->admin->statement('GRANT CONNECT ON DATABASE "'.$this->database.'" TO crm_core_worker');
        $this->app['config']->set('database.connections.tenant_queue.password', self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_WORKER'));
        $this->app['config']->set('database.connections.tenant_queue.sslmode', 'prefer');
        $keys = sodium_crypto_sign_keypair();
        $encode = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $this->app['config']->set('database.tenant_route_keys', ['test' => $encode(sodium_crypto_sign_publickey($keys))]);
        $workerUser = UuidV7::generate();
        $workerRole = UuidV7::generate();
        $this->admin->transaction(function () use ($workerUser, $workerRole): void {
            $this->bindFixtureScope($this->admin);
            $this->admin->table('org.org_users')->insert(['id' => $workerUser, 'full_name' => 'Project Worker',
                'email' => 'worker@example.test', 'locale' => 'ru', 'revocation_epoch' => 1]);
            $this->admin->table('org.org_company_members')->insert(['company_id' => $this->activeCompany, 'user_id' => $workerUser]);
            $this->insertAccessRole($workerRole, 'queue', []);
            $this->insertWebSession($workerRole, $workerUser);
        });
        $registry = ['keyId' => 'test', 'expiresAt' => time() + 60, 'workers' => [[
            'accountId' => self::ACCOUNT, 'companyId' => $this->activeCompany, 'actorId' => $workerUser,
            'activeRoleId' => $workerRole, 'activeRoleSlug' => 'queue', 'orgEpoch' => (string) $this->epoch(),
            'incarnation' => self::INCARNATION, 'generation' => self::GENERATION,
        ]]];
        $registry['signature'] = $encode(sodium_crypto_sign_detached(
            "crm-operation-workers/v1\0".(new JcsCanonicalizer())->canonicalizeValue($registry, zeroFloat: true), sodium_crypto_sign_secretkey($keys),
        ));
        sodium_memzero($keys);
        $previous = getenv('FLEXCRM_OPERATION_REGISTRY');
        $id = $this->createProject()['id'];
        $second = self::json($this->accessRequest('POST', self::PATH, ['code' => 'BLOCK', 'name' => 'Restricted']), 201)['data']['id'];
        putenv('FLEXCRM_OPERATION_REGISTRY='.json_encode($registry, JSON_THROW_ON_ERROR));
        $this->app['config']->set('database.connections.pgsql.username', 'crm_core_worker');
        try {
            $worker = $this->app->make(CrmOperationIntentDispatcher::class);
            $assignments = $this->admin->table('org.files_directory_intents')->where('company_id', $this->activeCompany);
            $pending = (clone $assignments)->whereNull('published_at')->whereNull('superseded_at')->pluck('id');
            self::assertCount(1, $pending);
            $eventId = $pending->first();
            $events = $this->admin->table('integration.events')->where('event_id', $eventId);
            $deliveries = $this->admin->table('integration.deliveries')->where('event_id', $eventId)
                ->where('consumer_name', InitialFilesDirectoryPublisher::CONSUMER);
            self::assertSame(0, $events->count());
            self::assertSame(0, $deliveries->count());

            // The dispatcher publishes the initial directory assignment and one project in separate queues.
            self::assertSame(2, $worker->dispatch(self::ACCOUNT, $this->activeCompany));
            self::assertNotNull($assignments->where('id', $eventId)->value('published_at'));
            self::assertSame(1, $events->count());
            self::assertSame(1, $deliveries->count());
            self::assertSame('ready', $this->admin->table('projects.projects')->where('id', $id)->value('provisioning_state'));
            self::assertSame('pending', $this->admin->table('projects.outbox_events')->where('project_id', $second)->value('state'));
            $this->admin->table('access.active_role_sessions')->where('active_role_id', self::ROLE)->update(['invalidated_at' => now()]);
            self::assertSame(0, $worker->dispatch(self::ACCOUNT, $this->activeCompany));
            self::assertSame(1, $events->count());
            self::assertSame(1, $deliveries->count());
            self::assertSame('uncertain', $this->admin->table('projects.outbox_events')->where('project_id', $second)->value('state'));
            self::assertCount(1, $this->sent['files.drives.ensure_entity_drive']);
        } finally {
            putenv($previous === false ? 'FLEXCRM_OPERATION_REGISTRY' : 'FLEXCRM_OPERATION_REGISTRY='.$previous);
            $this->app['config']->set('database.connections.pgsql.username', 'crm_core_runtime');
        }
    }

    public function test_local_creation_dispatches_once_and_replay_reuses_the_confirmed_spaces(): void
    {
        $this->app->when(\FlexCrm\Modules\Projects\Application\Actions\ProjectWorkspaceAction::class)
            ->needs('$inlineDelivery')->give(true);
        $created = $this->createProject();
        self::assertSame($created, $this->createProject());
        $read = self::json($this->accessRequest('GET', self::PATH.'/'.$created['id']), 200)['data'];
        self::assertSame('ready', $read['provisioning_state']);
        self::assertSame($this->spaces['chat'], $read['chat_space_id']);
        self::assertCount(1, $this->sent['files.drives.ensure_entity_drive']);
    }

    public function test_owner_retry_delivers_the_original_intent_and_only_exposes_a_confirmed_channel(): void
    {
        $project = $this->createProject();
        $id = $project['id'];
        $proof = $this->createStub(AccessProof::class);
        $proof->method('actorId')->willReturn(self::ACTOR);
        $proof->method('companyId')->willReturn($this->activeCompany);
        $proof->method('allows')->willReturnCallback(static fn ($permission) => $permission === 'messenger.channel.read');
        $read = fn () => $this->tenant(function () use ($proof, $id) {
            $scope = $this->app->make(ScopedDatabasePort::class);

            return $scope->run(function () use ($scope, $proof, $id) {
                $reader = new ProjectDirectory($scope->connection(), $proof);
                $projects = $reader->visible(false);
                $links = $reader->withChannelLinks($projects);
                self::assertNull($projects[$id]->chat_space_id);

                return $links[$id]->chat_space_id;
            });
        }, company: $this->activeCompany);
        self::assertNull($read());
        $this->app->when(\FlexCrm\Modules\Projects\Application\Actions\ProjectWorkspaceAction::class)
            ->needs('$inlineDelivery')->give(true);
        $response = $this->accessRequest('PATCH', self::PATH.'/'.$id, [
            'retryOperationId' => $project['operation_id'], 'expectedVersion' => 1,
        ]);
        self::assertSame(204, $response->getStatusCode(), $response->getContent());
        self::assertSame($this->spaces['chat'], $read());
    }

    public function test_legacy_readers_keep_the_project_but_cannot_bind_local_spaces_or_mutate_during_pending_archive(): void
    {
        $id = $this->createProject()['id'];
        self::assertSame(1, $this->work()['published']);
        $this->failure = 'feed';
        self::json($this->accessRequest('PATCH', self::PATH.'/'.$id, ['status' => 'archived', 'expectedVersion' => 1]), 503);
        $proof = $this->createStub(AccessProof::class);
        $proof->method('actorId')->willReturn(self::ACTOR);
        $proof->method('companyId')->willReturn($this->activeCompany);
        $proof->method('roleId')->willReturn(self::ROLE);
        $proof->method('principalType')->willReturn('spa');
        $proof->method('allows')->willReturn(true);
        $this->tenant(function () use ($proof, $id): void {
            $request = Request::create('/workspace', 'POST');
            $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $proof);
            $request->headers->add(['FlexCrm-Company-Id' => $this->activeCompany, 'FlexCrm-Active-Role' => self::ROLE]);
            $controller = $this->app->make(WorkspaceController::class);
            foreach (['member', 'project'] as $action) {
                self::assertSame(409, $controller($request, $action)->getStatusCode());
            }
            $scope = $this->app->make(ScopedDatabasePort::class);
            $scope->run(function () use ($scope, $proof, $id): void {
                $reader = new ProjectDirectory($scope->connection(), $proof);
                foreach ([$reader->page(false, '', 1, 25)['items'], $reader->visible(false), $reader->withChannelLinks($reader->visible(false))] as $projects) {
                    self::assertSame('Workspace', $projects[$id]->title);
                    self::assertNull($projects[$id]->chat_space_id);
                    self::assertNull($projects[$id]->drive_id);
                }
                try {
                    $ignored = $this->app->make(PgProjectRepository::class)->bumpAclEpochWithOutbox($id,
                        $this->accountId, UuidV7::generate(), 'legacy-dept', 'department', fn () => []);
                    unset($ignored);
                    self::fail('A department change bypassed the fence.');
                } catch (DomainProblem $problem) {
                    self::assertSame('projects.acl_epoch_bump_rejected', $problem->errorCode);
                }
            });
        }, company: $this->activeCompany);
        self::assertSame(1, $this->admin->table('projects.projects')->where('id', $id)->value('version'));
    }

    public function test_unreferenced_delete_reaches_all_owners_and_replays(): void
    {
        $id = $this->createProject()['id'];
        self::assertSame(1, $this->work()['published']);
        $rules = TaskTable::RecurrenceRules->qualified($this->admin);
        $rule = UuidV7::generate();
        $this->admin->table($rules)->insert([
            'id' => $rule, 'company_id' => $this->activeCompany, 'project_id' => $id, 'author_id' => self::ACTOR,
            'title' => 'Scheduled', 'rfc5545_rrule' => 'FREQ=DAILY', 'tz_name' => 'UTC', 'wall_time' => '09:00',
            'anchor_local_date' => '2026-01-01', 'catchup_policy' => 'skip_missed',
        ]);
        $sent = $this->sent;
        self::json($this->accessRequest('DELETE', self::PATH.'/'.$id), 409);
        self::assertSame($sent, $this->sent);
        self::assertSame(1, $this->admin->table($rules)->where('id', $rule)->delete());
        $delete = fn () => $this->accessRequest('DELETE', self::PATH.'/'.$id, [], ['Idempotency-Key' => 'delete-empty']);
        $reply = $delete();
        self::assertSame(204, $reply->getStatusCode(), $reply->getContent());
        self::assertSame(204, $delete()->getStatusCode());
        self::assertFalse($this->admin->table('projects.projects')->where('id', $id)->exists());
        foreach (['files', 'messenger', 'feed'] as $owner) {
            self::assertCount(1, $this->sent[$owner.'.projects.fence']);
        }
    }

    public function test_signed_busy_retries_original_child_operations_after_drive_ack(): void
    {
        $id = $this->createProject()['id'];
        $this->failure = 'busy';
        self::assertSame(1, $this->work()['retried']);
        $event = $this->admin->table('projects.outbox_events')->where('project_id', $id);
        self::assertSame('pending', (clone $event)->value('state'));
        $event->update(['available_at' => now()->subSecond()]);
        $this->failure = null;
        self::assertSame(1, $this->work()['published']);
        foreach (['files.drives.ensure_entity_drive', 'messenger.spaces.ensure_project_space'] as $name) {
            self::assertCount(2, $this->sent[$name]);
            self::assertSame($this->sent[$name][0], $this->sent[$name][1]);
        }
        self::assertCount(1, $this->sent['feed.groups.ensure_project_group']);
        self::assertSame($this->spaces['drive'], $this->admin->table('projects.projects')->where('id', $id)->value('drive_id'));
    }

    public function test_signed_permanent_conflict_stays_terminal(): void
    {
        $project = $this->createProject();
        $id = $project['id'];
        $this->failure = 'conflict';
        self::assertSame(1, $this->work()['dead_lettered']);
        $retry = ['retryOperationId' => $project['operation_id'], 'expectedVersion' => 1];
        self::assertSame(409, $this->accessRequest('PATCH', self::PATH.'/'.$id, $retry)->getStatusCode());
        self::assertSame('dead_letter', $this->admin->table('projects.outbox_events')->where('project_id', $id)->value('state'));
    }

    public function test_lease_taken_over_after_drive_ack_prevents_subsequent_send(): void
    {
        $id = $this->createProject()['id'];
        $this->failure = 'takeover';
        self::assertSame(0, $this->work()['published']);
        self::assertSame(['files.drives.ensure_entity_drive'], array_keys($this->sent));
        self::assertSame(2, $this->admin->table('projects.outbox_events')->where('project_id', $id)->value('fencing_token'));
    }

    public function test_changed_event_recovers_from_lost_redis_reply_and_rejects_stale_access_snapshots(): void
    {
        $id = $this->createProject()['id'];
        self::assertSame(1, $this->work()['published']);
        self::assertSame(204, $this->accessRequest('PATCH', self::PATH.'/'.$id, ['name' => 'Renamed', 'expectedVersion' => 1])->getStatusCode());
        $event = $this->admin->table('projects.outbox_events')->where('project_id', $id)->where('event_type', 'projects.workspace.changed.v1');
        $operation = (clone $event)->value('operation_id');
        $publisher = $this->app->make(AclEpochDeltaPublisher::class);
        $redis = $this->app->make('redis')->connection('cache');
        $key = 'projects:{'.$this->accountId.':'.$this->activeCompany.':'.$id.'}:events';
        $unreliable = new class($redis) {
            public function __construct(private object $redis) {}
            public function eval(...$arguments): never
            {
                $this->redis->eval(...$arguments);
                throw new \RuntimeException('Lost Redis ACK.');
            }
        };
        $this->app->instance(AclEpochDeltaPublisher::class, new AclEpochDeltaPublisher(redisConnection: fn () => $unreliable));
        self::assertSame(1, $this->work()['uncertain']);
        self::assertSame(1, $redis->xlen($key));
        $this->app->instance(AclEpochDeltaPublisher::class, $publisher);
        $event->update(['available_at' => now()->subSecond()]);
        self::assertSame(1, $this->work()['published']);
        self::assertSame(1, $redis->xlen($key));
        $this->tenant(function () use ($publisher, $id, $redis, $key, $operation): void {
            $publisher->workspaceChanged($this->accountId, $this->activeCompany, $id, UuidV7::generate(), 1, 1);
            self::assertSame(2, $redis->xlen($key));
            self::assertFalse($publisher->currentVersions($this->accountId, $this->activeCompany, $id, 1, 1));
            self::assertTrue($publisher->currentVersions($this->accountId, $this->activeCompany, $id, 1, 2));
            $this->expectExceptionMessage('Conflicting project operation.');
            $publisher->workspaceChanged($this->accountId, $this->activeCompany, $id, $operation, 1, 3);
        }, company: $this->activeCompany);
    }

    public function test_generation_change_rejects_an_otherwise_valid_unexpired_lease(): void
    {
        $id = $this->createProject()['id'];
        $this->failure = 'superseded';
        self::assertSame(0, $this->work()['published']);
        $event = $this->admin->table('projects.outbox_events')->where('project_id', $id)->first();
        self::assertSame('leased', $event->state);
        self::assertSame(2, $event->fencing_token);
        self::assertSame('provisioning', $this->admin->table('projects.projects')->where('id', $id)->value('provisioning_state'));
    }

    private function addCompanyMember(string $role = self::ROLE): array
    {
        $user = UuidV7::generate();
        $session = $this->admin->transaction(function () use ($user, $role): array {
            $this->bindFixtureScope($this->admin);
            $this->admin->table('org.org_users')->insert(['id' => $user, 'full_name' => 'Project Member',
                'email' => 'member@example.test', 'locale' => 'ru', 'revocation_epoch' => 1]);
            $this->admin->table('org.org_company_members')->insert(['company_id' => $this->activeCompany, 'user_id' => $user]);

            return $this->insertWebSession($role, $user);
        });

        return [$user, $session];
    }

    private function asMember(string $actor, array $session, string $method, string $path, array $input = [], string $role = self::ROLE, int $status = 200): array
    {
        $request = Request::create($path, $method, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: json_encode((object) $input, JSON_THROW_ON_ERROR));
        $request->headers->add(['Idempotency-Key' => UuidV7::generate()]);
        $binding = $this->admin->selectOne(<<<'SQL'
            SELECT r.code, r.role_revision, s.bound_role_revision, s.session_key, s.session_epoch,
                   f.access_epoch, f.org_scope_epoch, h.hierarchy_epoch, e.policy_epoch
              FROM access.acc_active_role_sessions s
              JOIN access.acc_user_role_assignments a ON a.id = s.assignment_id
               AND (a.principal_type, a.principal_id, a.company_id, a.role_id)
                 = (s.principal_type, s.principal_id, s.company_id, s.active_role_id)
              JOIN access.acc_roles r ON r.id = s.active_role_id AND r.account_id = s.account_id
              JOIN access.acc_epoch_fence f ON (f.principal_type, f.principal_id, f.company_id)
                 = (s.principal_type, s.principal_id, s.company_id)
              JOIN org.org_entitlement_cache e ON e.account_id = s.account_id
              JOIN org.org_tree_meta h ON h.id = 1
             WHERE s.account_id = ? AND s.company_id = ? AND s.principal_type = 'user' AND s.principal_id = ?
               AND s.active_role_id = ? AND s.id = ? AND a.id = ? AND s.channel = 'web_session'
               AND s.invalidated_at IS NULL AND a.revoked_at IS NULL AND r.deleted_at IS NULL AND NOT r.is_archived
               AND (r.company_id IS NULL OR r.company_id = s.company_id)
            SQL, [$this->accountId, $this->activeCompany, $actor, $role, $session['session'], $session['assignment']]);
        self::assertNotNull($binding);
        self::assertTrue(hash_equals($session['key'], $binding->session_key));
        self::assertSame($session['revision'], $binding->role_revision);
        self::assertSame($binding->role_revision, $binding->bound_role_revision);
        self::assertSame($session['access_epoch'], $binding->access_epoch);
        self::assertSame($this->epoch(), $binding->hierarchy_epoch);
        self::assertGreaterThan(0, $binding->org_scope_epoch);
        self::assertSame(1, $binding->session_epoch);
        self::assertSame(1, $binding->policy_epoch);
        $permissions = $this->admin->table('access.acc_role_permissions')->where('account_id', $this->accountId)
            ->where('role_id', $role)->where('effect', 'allow')->where('data_scope', 'company')
            ->where(fn ($query) => $query->whereNull('company_id')->orWhere('company_id', $this->activeCompany))
            ->pluck('permission_key')->all();
        $request->attributes->set(OrgAccessProof::class, new OrgAccessProof(
            $this->accountId, $this->activeCompany, $actor, $role, 'spa', $actor,
            $binding->access_epoch, $binding->policy_epoch, $binding->hierarchy_epoch,
            $permissions, sessionEpoch: $binding->session_epoch, roleRevision: $binding->role_revision, sessionKey: $binding->session_key,
        ));

        $selection = $this->selection($this->scopeRef([
            'actorId' => $actor, 'companyId' => $this->activeCompany, 'orgEpoch' => (string) $this->epoch(),
            'activeRoleId' => $role, 'activeRoleSlug' => $binding->code,
        ]));
        $response = self::json($this->dispatch($request, $selection), $status);
        return $status === 200 ? $response['data'] : $response;
    }

    public function test_add_and_rejoin_do_not_inherit_initial_space_receipts(): void
    {
        [$user, $session] = $this->addCompanyMember();
        $member = ['userId' => $user, 'role' => 'project_member'];
        $id = self::json($this->accessRequest('POST', self::PATH, [
            'code' => 'REJOIN', 'name' => 'Membership', 'visibility' => 'internal_company', 'memberRefs' => [$member],
        ]), 201)['data']['id'];
        self::assertSame(1, $this->work()['published']);
        $url = self::PATH.'/'.$id.'/members';
        $row = $this->asMember($user, $session, 'GET', self::PATH)[0];
        self::assertSame($this->spaces['chat'], $row['chat_space_id']);
        foreach ([1 => 'add', 3 => 'join'] as $version => $action) {
            self::json($this->accessRequest('POST', $url, ['action' => 'remove', 'expectedVersion' => $version] + $member), 200);
            $input = ['action' => $action, 'expectedVersion' => $version + 1] + $member;
            if ($action === 'join') {
                $this->asMember($user, $session, 'POST', $url, $input);
            } else {
                self::json($this->accessRequest('POST', $url, $input), 200);
            }
            $row = $this->asMember($user, $session, 'GET', self::PATH)[0];
            self::assertContains('tasks', $row['capabilities']);
            foreach (['chat' => 'chat_space_id', 'feed' => 'feed_group_id'] as $space => $field) {
                self::assertNotContains($space, $row['capabilities']);
                self::assertArrayNotHasKey($field, $row);
                self::assertSame('provisioning', $row['resources'][$space]);
            }
        }
    }

    public function test_owner_project_policy_remains_field_scoped(): void
    {
        $catalog = json_decode(file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/access-catalog.json'), true, flags: JSON_THROW_ON_ERROR);
        $grants = $catalog['presets']['system.account_owner']['grants'];
        $registry = $this->app->make(CompiledPermissionCatalog::class);
        self::assertSame('tasks.project.manage', $registry->resolveAlias('tsk.project.manage'),
            'Compile the CRM access catalog in the test runtime before testing a nested field denial.');
        $policies = [
            'tasks.project.manage' => $grants['tasks.project.manage']['field_policy'] + ['explicit_deny' => ['switches.drive']],
            'projects.member.manage' => $grants['projects.member.manage']['field_policy'],
        ];
        $role = UuidV7::generate();
        $this->admin->transaction(function () use ($role, $policies): void {
            $this->bindFixtureScope($this->admin);
            $this->insertAccessRole($role, 'project_restricted', []);
            foreach ($policies as $key => $policy) {
                [$module, $entity, $action] = explode('.', $key);
                $json = json_encode($policy, JSON_THROW_ON_ERROR);
                $this->admin->table('access.acc_role_permissions')->insert([
                    'account_id' => $this->accountId, 'company_id' => $this->activeCompany, 'role_id' => $role,
                    'module_key' => $module, 'entity_key' => $entity, 'action' => $action, 'permission_key' => $key,
                    'data_scope' => 'company', 'effect' => 'allow', 'field_policy_json' => $json, 'fls_overrides' => $json,
                ]);
            }
        });
        [$employee, $session] = $this->addCompanyMember($role);
        $stored = $this->admin->table('access.acc_role_permissions')->where('role_id', $role)
            ->where('company_id', $this->activeCompany)->where('data_scope', 'company')->where('effect', 'allow')
            ->get()->keyBy('permission_key');
        self::assertCount(2, $stored);
        foreach ($policies as $key => $policy) {
            foreach (['field_policy_json', 'fls_overrides'] as $column) {
                self::assertEquals($policy, json_decode($stored[$key]->$column, true, flags: JSON_THROW_ON_ERROR));
            }
        }
        $created = $this->asMember($employee, $session, 'POST', self::PATH, [
            'code' => 'ALLOWED', 'name' => 'Allowed nested field', 'switches' => ['chat' => true],
        ], $role, 201)['data'];
        self::assertSame('field_write_forbidden', $this->asMember($employee, $session, 'POST', self::PATH, [
            'code' => 'DENIED', 'name' => 'Denied nested field', 'switches' => ['drive' => true],
        ], $role, 403)['error_code']);
        foreach (['projects.projects', 'tasks.projects'] as $table) {
            self::assertSame([$created['id']], $this->admin->table($table)->where('company_id', $this->activeCompany)->pluck('id')->all());
        }
        self::assertSame([$created['id']], $this->admin->table('projects.outbox_events')->where('company_id', $this->activeCompany)
            ->where('event_type', 'ensure_project_spaces')->pluck('project_id')->all());
    }

    public function test_employee_without_management_permission_cannot_create_project(): void
    {
        $reader = UuidV7::generate();
        $this->admin->transaction(function () use ($reader): void {
            $this->bindFixtureScope($this->admin);
            $this->insertAccessRole($reader, 'project_reader', ['projects.project.view' => ['fields' => ['default_mode' => 'read_only']]]);
        });
        [$employee, $session] = $this->addCompanyMember($reader);
        $denied = $this->asMember($employee, $session, 'POST', self::PATH, ['code' => 'READER', 'name' => 'Denied'], $reader, 403);
        self::assertSame('authorization_denied', $denied['error_code']);
        self::assertFalse($this->admin->table('projects.projects')->where('company_id', $this->activeCompany)->exists());
    }

    public function test_roster_and_switches_are_projected_and_member_removal_is_fenced(): void
    {
        [$user] = $this->addCompanyMember();
        $input = ['code' => 'ROSTER', 'name' => 'Membership', 'goal' => 'First delivery', 'tags' => ['example'],
            'visibility' => 'private', 'memberRefs' => [['userId' => $user, 'role' => 'project_member']],
            'switches' => ['chat' => false, 'drive' => true, 'tasks' => true, 'feed' => true, 'notifications' => true]];
        $created = self::json($this->accessRequest('POST', self::PATH, $input), 201)['data'];
        $id = $created['id'];
        self::assertSame(1, $this->work()['published']);
        $row = self::json($this->accessRequest('GET', self::PATH), 200)['data'][0];
        self::assertSame($this->activeCompany, $row['company_id']);
        self::assertCount(2, $row['memberRefs']);
        self::assertSame('First delivery', $row['goal']);
        self::assertArrayNotHasKey('chat_space_id', $row);
        $url = self::PATH.'/'.$id.'/members';
        $body = ['action' => 'remove', 'userId' => $user, 'role' => 'project_member', 'expectedVersion' => 1];
        self::json($this->accessRequest('POST', $url, ['expectedVersion' => 2] + $body), 409);
        $key = ['Idempotency-Key' => 'remove-project-member'];
        $out = self::json($this->accessRequest('POST', $url, $body, $key), 200)['data'];
        self::assertSame(2, $out['version']);
        self::assertSame($out, self::json($this->accessRequest('POST', $url, $body, $key), 200)['data']);
        self::assertCount(1, self::json($this->accessRequest('GET', self::PATH.'/'.$id), 200)['data']['memberRefs']);
        self::json($this->accessRequest('POST', $url, ['userId' => UuidV7::generate(), 'action' => 'add', 'expectedVersion' => 2] + $body), 403);
    }

    public function test_expired_lease_cannot_ack_or_publish_ready(): void
    {
        $id = $this->createProject()['id'];
        $this->failure = 'lease';
        self::assertSame(0, $this->work()['published']);
        self::assertSame('leased', $this->admin->table('projects.outbox_events')->where('project_id', $id)->value('state'));
        self::assertSame('provisioning', $this->admin->table('projects.projects')->where('id', $id)->value('provisioning_state'));
        self::assertSame(1, $this->work()['expired_to_uncertain']);
    }
}
