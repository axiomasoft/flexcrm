<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Tasks;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Client\{WireClient, WireTransportInterface};
use FlexChassis\Wire\{WireError, WireOperation, WireProtocol, WireRequest, WireResponse, WireResult};
use FlexCrm\Modules\Tasks\Presentation\Wire\MessageTaskLinksWireController;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\CreateTaskFromSourceRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Wire\ReadSceneSourceClient;
use FlexCrm\Tests\CrmCore\Feature\Projects\ProjectHttpTestCase;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\Group;
use Illuminate\Http\Request;

require_once dirname(__DIR__).'/Projects/ProjectWorkspaceTest.php';

#[Group('pg-integration')]
final class CreateTaskFromSourceTest extends ProjectHttpTestCase
{
    private const string CREATE = '/api/v1/tasks/tasks/from-source';

    private int $calls = 0;
    private bool $revoked = false;
    private bool $stale = false;

    protected function taskFeatures(): array
    {
        return parent::taskFeatures() + ['comms.messenger.enabled' => true];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin->transaction(function (): void {
            $this->bindFixtureScope($this->admin);
            $this->admin->table('access.acc_role_permissions')->where('role_id', self::ROLE)
                ->whereIn('permission_key', ['tsk.task.create', 'tsk.task.view'])->delete();
        });
        $this->taskGrant('tasks.task.create', ['default_mode' => 'hidden', 'fields' => array_fill_keys(
            ['title', 'assignee_id', 'requires_acceptance'], ['mode' => 'read_write'],
        )]);
        $this->taskGrant('tasks.task.view', ['default_mode' => 'hidden', 'fields' => array_fill_keys(
            ['id', 'title'], ['mode' => 'read_only'],
        )]);
        $this->taskGrant('messenger.channel.read');
        $this->admin->table('access.active_role_sessions')->where('active_role_id', self::ROLE)->update([
            'bound_role_revision' => $this->admin->table('access.roles')->where('id', self::ROLE)->value('role_revision'),
        ]);
        $transport = new class($this->reference(...)) implements WireTransportInterface {
            public function __construct(private \Closure $send) {}
            public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
            {
                return ($this->send)($request, $audienceCell);
            }
        };
        $client = new WireClient($this->app->make(WireProtocol::class), $transport, $this->app['db']->getConnections(...));
        $this->app->when(CreateTaskFromSourceRepository::class)->needs(WireClient::class)->give(static fn () => $client);
    }

    private function reference(WireRequest $request, string $cell): WireResponse
    {
        ++$this->calls;
        foreach ($this->app['db']->getConnections() as $connection) {
            self::assertSame(0, $connection->transactionLevel());
        }
        if ($cell === 'files') {
            $peer = $this->protocol($cell);
            $call = $peer->verifyRequest($request, new WireOperation(ReadSceneSourceClient::OPERATION,
                'POST', ReadSceneSourceClient::PATH, mutation: false));
            self::assertSame(self::ACTOR, $call->context->actorId);
            self::assertSame($this->activeCompany, $call->context->scopeId);
            $result = $this->revoked ? $peer->failure(new WireError('scene_source_unavailable', 404, 'Unavailable.'), $call->traceparent)
                : WireResult::applied((object) [
                    'source' => $call->payload(),
                    'revisionId' => UuidV7::generate(),
                    'accessEpoch' => 1,
                    'principalAccessEpoch' => $call->context->accessEpoch + (int) $this->stale,
                    'roleRevision' => $call->context->roleRevision,
                    'projectId' => null,
                ]);

            return $peer->response($call, $result);
        }

        self::assertSame('messenger', $cell);
        $peer = $this->protocol($cell);
        $call = $peer->verifyRequest($request, new WireOperation(CreateTaskFromSourceRepository::REFERENCE,
            'POST', CreateTaskFromSourceRepository::PATH, mutation: false));
        self::assertSame(self::ACTOR, $call->context->actorId);
        self::assertSame($this->activeCompany, $call->context->scopeId);
        self::assertEqualsCanonicalizing(['kind', 'space', 'channelId', 'messageId'], array_keys((array) $call->payload()));
        $result = $this->revoked ? $peer->failure(new WireError('message_unavailable', 404, 'Unavailable.'), $call->traceparent)
            : WireResult::applied((object) [
                'source' => $call->payload(), 'accessEpoch' => 1,
                'principalAccessEpoch' => $call->context->accessEpoch + (int) $this->stale,
                'roleRevision' => $call->context->roleRevision, 'projectId' => null,
            ]);

        return $peer->response($call, $result);
    }

    public function test_lost_response_replays_one_task_and_origin_before_contacting_the_source_again(): void
    {
        $source = ['kind' => 'message', 'space' => 'messenger', 'channelId' => UuidV7::generate(), 'messageId' => UuidV7::generate()];
        $input = ['source' => $source, 'title' => 'Task from message', 'assigneeId' => self::ACTOR, 'requiresAcceptance' => true];
        $headers = ['Idempotency-Key' => UuidV7::generate()];
        $writes = [];
        $this->app['events']->listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$writes): void {
            if ($query->connectionName === 'tenant'
                && preg_match('/insert into "tasks"\."((?:tsk_)?tasks|task_origins)"|integration.store_operation_v1|publish_(?:ordered_)?event_v1/i', $query->sql)) {
                $writes[] = $query->connection->getPdo()->query('SELECT pg_current_xact_id()::text')->fetchColumn();
            }
        });

        // Discard the first HTTP result after the host has committed. Recover only from the same key.
        $reported = [];
        $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(static function (\Throwable $error) use (&$reported): void {
            $reported[] = $error::class.': '.$error->getMessage().' at '.$error->getFile().':'.$error->getLine();
        });
        self::json($this->accessRequest('POST', self::CREATE, ['dueAt' => '2030-01-01T10:00:00Z'] + $input), 403);
        self::assertSame(0, $this->calls);
        $first = $this->accessRequest('POST', self::CREATE, $input, $headers);
        self::assertSame(201, $first->getStatusCode(), (string) $first->getContent().' '.implode('; ', $reported));
        $this->revoked = true;
        $result = self::json($this->accessRequest('POST', self::CREATE, $input, $headers), 201);
        self::assertSame(1, $this->calls);
        self::assertCount(5, $writes);
        self::assertCount(1, array_unique($writes));
        self::assertEqualsCanonicalizing(['id', 'version', 'origin'], array_keys($result));
        self::assertEquals(['kind' => 'message', 'space' => 'messenger'], $result['origin']);
        $id = $result['id'];
        $tasks = $this->admin->table(TaskTable::Tasks->qualified($this->admin))->where('title', $input['title']);
        self::assertSame([$id], (clone $tasks)->pluck('id')->all());
        self::assertTrue((clone $tasks)->value('requires_acceptance'));
        self::assertNull((clone $tasks)->value('description'));
        $origins = $this->admin->table('tasks.task_origins')->where('item_id', $source['messageId']);
        self::assertSame([$id], (clone $origins)->pluck('task_id')->all());
        $legacy = self::json($this->accessRequest('GET', '/api/v1/tasks/tasks/'.$id, raw: ''), 200);
        self::assertSame($id, $legacy['data']['id']);
        self::assertArrayNotHasKey('source', $legacy['data']);
        $this->accessProblem($this->accessRequest('POST', self::CREATE, ['title' => 'Different'] + $input, $headers), 409, 'idempotency_conflict');
        $url = '/api/v1/tasks/tasks/'.$id.'/source';
        self::assertSame(['state' => 'unavailable'], self::json($this->accessRequest('GET', $url, raw: ''), 200));
        self::json($this->accessRequest('GET', $url.'?id='.UuidV7::generate(), raw: ''), 422);
        self::json($this->accessRequest('GET', $url, raw: json_encode(['id' => UuidV7::generate()], JSON_THROW_ON_ERROR)), 422);
        self::json($this->accessRequest('POST', self::CREATE, $input), 404);
        $this->revoked = false;
        $this->stale = true;
        self::json($this->accessRequest('POST', self::CREATE, $input), 503);
        self::assertSame(1, (clone $origins)->count());
        self::assertSame(1, (clone $tasks)->count());
        $this->stale = false;
        self::assertEquals(['state' => 'available', 'source' => $source], self::json($this->accessRequest('GET', $url, raw: ''), 200));
        $new = self::json($this->accessRequest('POST', self::CREATE, $input), 201);
        self::assertNotSame($id, $new['id']);
        self::assertSame(2, (clone $origins)->count());
        self::json($this->accessRequest('POST', self::CREATE, ['source' => $source + ['body' => 'Not a reference']] + $input), 422);
        self::json($this->accessRequest('POST', self::CREATE, ['assigneeId' => UuidV7::generate()] + $input), 403);
        self::assertSame(2, (clone $tasks)->count());
    }

    public function test_message_links_continuation_is_bound_to_source_and_role_versions(): void
    {
        $source = ['kind' => 'message', 'space' => 'messenger', 'channelId' => UuidV7::generate(), 'messageId' => UuidV7::generate()];
        $tasks = [];
        for ($i = 0; $i < 12; ++$i) {
            $result = self::json($this->accessRequest('POST', self::CREATE, [
                'source' => $source, 'title' => 'Linked task '.$i, 'assigneeId' => self::ACTOR, 'requiresAcceptance' => true,
            ]), 201);
            $tasks[] = $result['id'];
        }
        $this->admin->transaction(function () use ($tasks): void {
            $this->bindFixtureScope($this->admin);
            foreach ($tasks as $i => $task) {
                // Reverse creation order, with equal timestamps to exercise the UUID tie-break.
                $this->admin->table('tasks.task_origins')->where('task_id', $task)->update([
                    'created_at' => sprintf('2026-01-%02dT00:00:00Z', 6 - intdiv($i, 2)),
                ]);
            }
        });
        $expected = $this->admin->table('tasks.task_origins')->where('item_id', $source['messageId'])
            ->orderBy('created_at')->orderBy('id')->pluck('task_id')->all();
        self::assertCount(12, $expected);
        $body = ['source' => $source, 'accessEpoch' => 1];
        $first = $this->links($body);
        self::assertSame(200, $first->status, json_encode($first->problem));
        self::assertSame(array_slice($expected, 0, 10), array_column($first->data->data, 'taskId'));
        self::assertNotEmpty($first->data->next_cursor);
        $continuation = $body + ['cursor' => $first->data->next_cursor];
        $second = $this->links($continuation);
        self::assertSame(200, $second->status);
        self::assertSame(array_slice($expected, 10), array_column($second->data->data, 'taskId'));
        self::assertNull($second->data->next_cursor);
        self::assertSame(422, $this->links(['source' => $source])->status);
        self::assertSame(422, $this->links(['accessEpoch' => 0] + $body)->status);
        self::assertSame(422, $this->links(['accessEpoch' => 2] + $continuation)->status);
        $this->taskGrant('tasks.task.view', ['default_mode' => 'hidden', 'fields' => ['id' => ['mode' => 'read_only']]]);
        $this->admin->table('access.active_role_sessions')->where('active_role_id', self::ROLE)->update([
            'bound_role_revision' => $this->admin->table('access.roles')->where('id', self::ROLE)->value('role_revision'),
        ]);
        self::assertSame(422, $this->links($continuation)->status);
        $renewed = $this->links($body);
        self::assertSame(200, $renewed->status);
        self::assertSame(array_slice($expected, 0, 10), array_column($renewed->data->data, 'taskId'));
    }

    public function test_canvas_sticky_creates_idempotent_task_and_rejects_missing_shape(): void
    {
        $source = ['kind' => 'canvas', 'nodeId' => UuidV7::generate(), 'objectId' => UuidV7::generate()];
        $input = ['source' => $source, 'title' => 'Task from sticky', 'assigneeId' => self::ACTOR, 'requiresAcceptance' => false];
        $headers = ['Idempotency-Key' => UuidV7::generate()];

        $first = self::json($this->accessRequest('POST', self::CREATE, $input, $headers), 201);
        self::assertSame(['kind' => 'canvas', 'nodeId' => $source['nodeId'], 'objectId' => $source['objectId']], $first['origin']);

        // Replay returns the exact same task without contacting Files again
        $this->revoked = true;
        $replayed = self::json($this->accessRequest('POST', self::CREATE, $input, $headers), 201);
        self::assertSame($first['id'], $replayed['id']);
        self::assertSame(1, $this->calls);

        // Missing shape rejected before Tasks commit
        self::json($this->accessRequest('POST', self::CREATE, $input), 404);
    }

    private function links(array $body): WireResult
    {
        $peer = $this->protocol('messenger');
        $epoch = $this->admin->table('access.acc_epoch_fence')->where([
            'principal_type' => 'user', 'principal_id' => self::ACTOR, 'company_id' => $this->activeCompany,
        ])->first();
        $claims = [
            'issuer_cell' => 'messenger', 'audience_cell' => 'crm', 'account_id' => $this->accountId,
            'incarnation' => $this->bindingMarker->incarnation, 'company_id' => $this->activeCompany,
            'company_mode' => 'scoped', 'actor_id' => self::ACTOR, 'active_role_id' => self::ROLE,
            'active_role_slug' => 'auditor', 'role_revision' => (int) $this->admin->table('access.roles')->where('id', self::ROLE)->value('role_revision'),
            'policy_epoch' => 1, 'access_epoch' => (int) $epoch->access_epoch, 'org_epoch' => $this->epoch(),
            'issued_at_unix_ms' => 0, 'nonce' => str_repeat('0', 32), 'hop_count' => 0,
        ];
        $signed = $peer->request(new WireOperation(MessageTaskLinksWireController::OPERATION, 'POST', MessageTaskLinksWireController::PATH, mutation: false),
            WireContext::fromClaims($claims, $peer->headers), UuidV7::generate(), null,
            json_encode($body, JSON_THROW_ON_ERROR), 2000, '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01');
        $request = Request::create('https://crm.test'.MessageTaskLinksWireController::PATH, 'POST', content: $signed->body);
        $request->headers->add($signed->headers);
        foreach ($this->app['router']->getRoutes() as $route) {
            $route->flushController();
        }
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        return $peer->verifyResponse($signed, 'crm', new WireResponse($response->getStatusCode(), $response->headers->all(), (string) $response->getContent()))->result;
    }

}
