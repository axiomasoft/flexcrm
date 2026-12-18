<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Feed;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexChassis\Wire\Client\{WireClient, WireTransportInterface};
use FlexChassis\Wire\Signing\{InMemoryRingNonceStore, WireHeaderConfig};
use FlexChassis\Wire\{WireOperation, WireProtocol, WireRequest, WireResponse, WireResult};
use FlexCrm\Modules\Feed\Contracts\FeedGroupStorage;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\FeedDatabase;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\FeedPanelProvider;
use FlexCrm\Modules\Feed\Infrastructure\Wire\{FeedWireClient, ReadProjectWriteScopeClient};
use FlexCrm\Modules\Feed\Presentation\Wire\ApplyProjectFenceHandler;
use FlexCrm\Modules\Feed\Tests\Integration\FeedPostgresFixture;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use SocKit\Audience\Data\{AudienceSpec, AudienceSubject, AuthorizationDecision, GroupRef};
use SocKit\Audience\Enums\AuthorizationStatus;
use SocKit\Operations\Contracts\MutationAuthorityFence;
use SocKit\Operations\Data\MutationRequest;
use SocKit\Operations\OperationHandles;
use SocKit\Panels\Data\PanelId;
use SocKit\Support\Data\HostEntityRef;
use SocKit\Surfaces\Data\{Incarnation, SurfaceKindId, SurfaceRef, TargetRef};

require_once __DIR__.'/ProjectWireAdmissionTest.php';

final class ProjectGroupFenceTest extends ServiceComponentTestCase
{
    use ProjectWireFixture;

    public function testTheWriterAndArchiveContendOnOneFenceAndCannotReuseAuthority(): void
    {
        $id = FeedPostgresFixture::id(...);
        $ensure = $id();
        $group = $this->command($ensure, $this->body)->data->groupId;
        $this->assertNoPublication($group);
        $project = $this->body['projectId'];
        $path = ApplyProjectFenceHandler::PATH;
        $operation = $id();
        $archive = ['projectId' => $project, 'resourceId' => $group, 'nextEpoch' => 8, 'decision' => 'archive', 'operationId' => $operation];
        $db = $this->runtimeConnection();
        $database = $this->app->make(FeedDatabase::class);
        $peer = $this->signedProjectsPeer($group);
        $request = Request::create('/');
        $request->attributes->set(FeedAccess::class, $this->owner);
        $this->app->instance('request', $request);
        $surface = new SurfaceRef(new PanelId(FeedPanelProvider::ID), new SurfaceKindId('flexcrm.group-feed'),
            new HostEntityRef('group', $this->owner->companyId().':'.$group), new Incarnation(1));
        $handle = $this->app->make(OperationHandles::class)->forSurface($surface);
        $mutation = new MutationRequest('posts.create', new AudienceSubject('posts.owner', AudienceSpec::direct($handle->actor->actor),
            null, $surface, $handle->actor->installation), 'publish', AuthorizationDecision::allow('known safety outcome'), 'posts.v1',
            new TargetRef($surface->host, $surface->incarnation), AudienceSpec::group(new GroupRef($group)));
        $fence = $this->app->make(MutationAuthorityFence::class);
        $peer->writable = false;
        try {
            $fence->capture($handle, $mutation);
            self::fail('A pending CRM restriction issued a publication permit.');
        } catch (DomainProblem $denied) {
            self::assertSame('feed.project_write_denied', $denied->errorCode);
        }
        $peer->writable = true;
        $first = $fence->capture($handle, $mutation);
        self::assertNotSame('', $first);
        $database->run($this->owner->scope, function (Connection $tx) use ($fence, $handle, $mutation, $first, $archive, $operation, $path): void {
            self::assertSame('feed_runtime', $tx->scalar('SELECT session_user'));
            self::assertTrue($fence->recheck($handle, $mutation, $first)->isAllowed());
            self::assertSame(AuthorizationStatus::Unknown, $fence->recheck($handle, $mutation, $first)->status);
            self::assertSame('409', $this->compete($operation, $archive, $path));
        });

        $worker = FeedPostgresFixture::connect($db, 'feed_worker');
        TenantSqlTransaction::run($worker, $this->owner->scope, function (Connection $tx) use ($archive, $operation, $path): void {
            self::assertSame('feed_worker', $tx->scalar('SELECT session_user'));
            $tx->selectOne('SELECT feed.lock_project_group_write_v1(?, ?, ?, ?)',
                [$this->owner->companyId(), $archive['projectId'], $archive['resourceId'], 7], false);
            self::assertSame(409, $this->command($operation, $archive, $path)->status);
        });
        self::assertNull($worker->scalar("SELECT nullif(current_setting('feed.project_binding_generation', true), '')"));
        $this->app->instance('request', $request);
        $second = $fence->capture($handle, $mutation);
        self::assertNotSame($first, $second);
        self::assertSame(3, $peer->calls);
        self::assertSame(422, $this->command($operation, $archive, $path, key: $id())->status);
        $receipt = $this->command($operation, $archive, $path);
        self::assertSame(200, $receipt->status);
        self::assertSame(8, $receipt->data->appliedEpoch);
        self::assertSame($operation, $receipt->data->operationId);
        $again = $this->command($operation, $archive, $path);
        self::assertTrue($again->replayed);
        self::assertEquals($receipt->data, $again->data);
        self::assertSame(409, $this->command($operation, array_replace($archive, ['decision' => 'restrict']), $path)->status);
        $old = $id();
        self::assertSame(409, $this->command($old, array_replace($archive, ['operationId' => $old, 'nextEpoch' => 7]), $path)->status);
        self::assertSame(409, $this->command($id(), $this->body)->status);
        self::assertSame(409, $this->command($ensure, $this->body)->status);
        $newer = $id();
        self::assertSame(200, $this->command($newer, array_replace($archive, ['operationId' => $newer, 'nextEpoch' => 9]), $path)->status);
        self::assertSame(409, $this->command($operation, $archive, $path)->status);
        $database->run($this->owner->scope, static function () use ($fence, $handle, $mutation, $second): void {
            self::assertSame(AuthorizationStatus::Deny, $fence->recheck($handle, $mutation, $second)->status);
        });
        self::assertSame(3, $peer->calls);
        self::assertSame(0, $db->transactionLevel());
        self::assertNull($db->scalar("SELECT nullif(current_setting('feed.project_binding_generation', true), '')"));
        $this->assertNoPublication($group);
    }

    private function assertNoPublication(string $group): void
    {
        foreach ([['surface' => 'group.feed', 'target_id' => $group], ['groupId' => $group]] as $target) {
            $request = Request::create('/api/v1/feed/posts', 'POST', $target + ['kind' => 'post', 'title' => 'Project group']);
            $request->attributes->set(FeedAccess::class, $this->owner);
            $kernel = $this->app->make(Kernel::class);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
            self::assertSame(403, $response->getStatusCode());
        }
        $this->app->make(FeedDatabase::class)->run($this->owner->scope, function (Connection $db) use ($group): void {
            self::assertSame([], $this->app->make(FeedGroupStorage::class)->list($this->owner, null, 100));
            self::assertSame(0, $db->table('feed.sck_posts')->where('host_key', $this->owner->companyId().':'.$group)->count());
            self::assertSame(0, $db->table('feed.post_meta')->where('group_id', $group)->count());
            self::assertSame(0, $db->scalar("SELECT count(*) FROM feed.search_feed_ids_v1('Project group', 20)"));
        });
    }

    /** The pre-F2.1 development lane has no CRM provider. Only the remote transport is synthetic. */
    private function signedProjectsPeer(string $group): WireTransportInterface
    {
        $headers = static fn ($cell) => new WireHeaderConfig('FlexCrm', $cell, ['central', 'crm', 'feed'],
            'central', 'Context-Sig', 'company_id', 'company_mode');
        $keys = new MountedWireKeys(new FileSecrets($this->keys));
        $crm = new WireProtocol($headers('crm'), $keys, nonceStore: new InMemoryRingNonceStore());
        $peer = new class($crm, $this->owner, $this->body['projectId'], $group) implements WireTransportInterface {
            public int $calls = 0;
            public bool $writable = true;

            public function __construct(private WireProtocol $crm, private FeedAccess $owner, private string $project, private string $group) {}

            public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
            {
                $call = $this->crm->verifyRequest($request, new WireOperation(ReadProjectWriteScopeClient::OPERATION,
                    'POST', ReadProjectWriteScopeClient::PATH, mutation: false));
                $body = $call->payload();
                if ($audienceCell !== 'crm' || $call->context->issuerCell !== 'feed' || $call->context->actorId !== $this->owner->actorId()
                    || $call->context->scopeId !== $this->owner->companyId() || $body->projectId !== $this->project
                    || $body->resourceId !== $this->group || $body->action !== 'project.feed.publish' || $body->expectedEpoch !== 7) {
                    throw new \LogicException('Unbound owner permission request.');
                }
                ++$this->calls;

                return $this->crm->response($call, WireResult::applied((object) ['writable' => $this->writable, 'aclEpoch' => 7, 'projectVersion' => 11]));
            }
        };
        $wire = new WireClient(new WireProtocol($headers('feed'), $keys), $peer, $this->app['db']->getConnections(...));
        $this->app->instance(FeedWireClient::class, new FeedWireClient($wire, $headers('feed')));

        return $peer;
    }
}
