<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Integration;

use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\{FeedPanelProvider, SocKitPanelMigration};
use Illuminate\Database\{Connection, ConnectionResolver, ConnectionResolverInterface};
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use SocKit\Actors\Data\ActorContext;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Data\{AudienceSpec, AudienceVerdict, AuthorizationDecision};
use SocKit\Operations\Data\{CommandEnvelope, OperationHandle};
use SocKit\Operations\OperationHandles;
use SocKit\Panels\Data\PanelId;
use SocKit\Posts\Posts;
use SocKit\Schema\Internal\SnapshotDdl;
use SocKit\Support\Data\{CommandKey, CommandNamespace, HostEntityRef, ResourceRef, Revision};
use SocKit\Support\Enums\ResourceKind;
use SocKit\Surfaces\Contracts\{TargetResolver, TargetWriteFence};
use SocKit\Surfaces\Data\{Incarnation, SurfaceKindId, SurfaceRef, TargetRef, TargetResolution};
use SocKit\Surfaces\Enums\TargetLifecycle;
use SocKit\Testing\FakeActionAuthorizer;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__.'/../Support/FeedPostgresFixture.php';

#[Group('postgres')]
final class CompanyFeedSocKitPostgresTest extends ServiceComponentTestCase
{
    public function testDoctorIsRegisteredAndRecognizesTheEnforcedFeedPanel(): void
    {
        self::assertSame('enforced', $this->app->make('config')->get('sockit.storage.rls_mode'));
        [$schema, $physical] = SocKitPanelMigration::compile($this->runtimeConnection());
        self::assertSame('feed', $physical->location->schema);
        $ddl = (new SnapshotDdl())->compile($schema->jsonSerialize(), $physical);
        self::assertEqualsCanonicalizing(array_map(static fn (string $name): string => '"feed"."sck_'.$name.'"', SocKitPanelMigration::TABLES), $ddl['tables']);
        $output = new BufferedOutput();
        $kernel = $this->app->make(\Illuminate\Contracts\Console\Kernel::class);
        $exit = $kernel->call('sockit:doctor', [
            '--panel' => FeedPanelProvider::ID, '--configuration-only' => true, '--json' => true,
        ], $output);
        $report = json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $exit, json_encode($report, JSON_THROW_ON_ERROR));
        self::assertSame('configured', $report['status']);
        self::assertSame(FeedPanelProvider::ID, $report['panel']);
    }

    public function testAudienceReadersRunAsTheirDeclaredDefinerWithAnEmptyScope(): void
    {
        $db = $this->runtimeConnection();
        $row = $db->selectOne(<<<'SQL'
            SELECT pg_get_userbyid(proowner) AS owner,
                   feed.can_read_feed_audience_v1(NULL, 'holding.feed', NULL, NULL) AS audience,
                   feed.feed_department_matches_v1(NULL, NULL, NULL) AS department,
                   (SELECT count(*) FROM feed.search_feed_ids_v1('feed', 20)) AS posts,
                   (SELECT count(*) FROM feed.feed_announcement_audience_v1(NULL)) AS recipients
              FROM pg_proc WHERE oid = 'feed.can_read_feed_audience_v1(uuid,text,ext.ltree,uuid)'::regprocedure
            SQL);
        self::assertSame('org_tree_reader', $row->owner);
        self::assertFalse($row->audience);
        self::assertFalse($row->department);
        self::assertSame(0, (int) $row->posts);
        self::assertSame(0, (int) $row->recipients);
    }

    public function testEveryPanelTableHidesAnotherCompanyThroughPdo(): void
    {
        $db = $this->runtimeConnection();
        $origin = FeedPostgresFixture::access($db, []);
        $other = FeedPostgresFixture::access($db, [], actor: $origin->actorId(), account: $origin->accountId());
        $tx = $this->app->make(FeedTransaction::class);
        $probes = $tx->run($origin->scope, fn (): array => $this->seedPanelRows($db, $origin));
        self::assertSame(SocKitPanelMigration::TABLES, array_keys($probes));

        foreach ([[$origin, 1], [$other, 0]] as [$access, $count]) {
            $tx->run($access->scope, static function () use ($db, $probes, $count): void {
                $pdo = $db->getPdo();
                self::assertSame('feed_runtime', $pdo->query('SELECT current_user')->fetchColumn());
                foreach ($probes as $name => [$column, $id]) {
                    $statement = $pdo->prepare("SELECT count(*) FROM feed.sck_{$name} WHERE {$column} = ?");
                    $statement->execute([$id]);
                    self::assertSame($count, (int) $statement->fetchColumn(), $name);
                }
            });
        }
    }

    public function testNativeErasureRedactsAllThreeHistoricalRevisions(): void
    {
        $db = $this->runtimeConnection();
        $access = FeedPostgresFixture::access($db, []);
        $request = Request::create('/');
        $request->attributes->set(FeedAccess::class, $access);
        $this->app->instance('request', $request);
        $probes = $this->app->make(FeedTransaction::class)->run($access->scope, fn (): array => $this->seedPanelRows($db, $access));
        $postId = $probes['posts'][1];

        // Exercise the upstream command in isolation from the unqualified host transaction integration.
        $owner = FeedPostgresFixture::connect($db, (string) getenv('TEST_PGUSERNAME'), admin: true);
        $this->app->instance(ConnectionResolverInterface::class, new ConnectionResolver(['pgsql' => $owner]));
        $this->app->instance(ActionAuthorizer::class, (new FakeActionAuthorizer())->allow('posts.erase'));
        $this->app->instance(TargetResolver::class, new ErasureFixtureTarget());
        $surface = new SurfaceRef(new PanelId(FeedPanelProvider::ID), new SurfaceKindId('flexcrm.company-feed'),
            new HostEntityRef('company', $access->companyId()), new Incarnation(1));
        $handle = $this->app->make(OperationHandles::class)->forSurface($surface);
        $audience = json_encode(AudienceSpec::direct($handle->actor->actor)->toWire(), JSON_THROW_ON_ERROR);
        $media = '[{"owner":"test","id":"fixture-media"}]';
        $owner->table('feed.sck_posts')->where('id', $postId)->update([
            'revision' => 3, 'audience' => $audience, 'media_refs' => $media,
        ]);
        $revisions = $owner->table('feed.sck_post_revisions')->where('post_id', $postId);
        $revisions->update(['audience' => $audience, 'media_refs' => $media, 'reason' => 'private historical reason']);
        $first = (array) $revisions->first();
        foreach ([2, 3] as $revision) {
            $owner->table('feed.sck_post_revisions')->insert(array_replace($first, [
                'id' => FeedPostgresFixture::id(), 'revision' => $revision, 'action' => 'edit', 'body' => 'Edit '.$revision,
            ]));
        }
        $columns = ['id', 'post_id', 'revision', 'actor_ref', 'action', 'created_at'];
        $history = $revisions->orderBy('revision')->get($columns)->all();

        $resource = new ResourceRef($surface->panel, ResourceKind::Post, $postId);
        $posts = $this->app->make(Posts::class);
        $revision = new Revision(3);
        $result = $posts->erase($handle, $resource, new CommandEnvelope(
            new CommandKey(FeedPostgresFixture::id()),
            new CommandNamespace($handle->actor->installation, $surface->panel, 'feed.qualification', 'posts.erase'),
            $posts->eraseDigest($handle, $resource, $revision),
            $revision,
        ));
        self::assertTrue($result->operation->isSuccess(), $result->operation->problem?->value ?? '');
        self::assertEquals($history, $revisions->limit(3)->get($columns)->all());
        $post = $owner->table('feed.sck_posts')->where('id', $postId)->first();
        self::assertNull($post->body);
        self::assertSame('erased', $post->content_state);
        self::assertNotNull($post->erased_at);
        self::assertSame('[]', $post->media_refs);
        $redacted = $revisions->limit(4)->get()->all();
        self::assertCount(4, $redacted);
        self::assertSame('erase', $redacted[3]->action);
        foreach ($redacted as $row) {
            self::assertNull($row->body);
            self::assertNull($row->reason);
            self::assertSame('[]', $row->media_refs);
        }
    }

    /** @return array<string,array{string,string}> */
    private function seedPanelRows(Connection $db, FeedAccess $access): array
    {
        $id = FeedPostgresFixture::id(...);
        $company = $access->companyId();
        $actor = 'user:'.$access->actorId();
        $now = $db->raw('statement_timestamp()');
        $surface = ['installation' => $access->accountId(), 'panel' => FeedPanelProvider::ID,
            'host_type' => 'company', 'host_key' => $company];
        $kernel = $surface + ['kind' => 'flexcrm.company-feed', 'incarnation' => 1];
        $entity = $surface + ['surface_kind' => 'flexcrm.company-feed', 'surface_incarnation' => 1];
        $dates = ['created_at' => $now, 'updated_at' => $now];
        $group = $id();
        $post = $id();
        $instance = $id();
        $digest = static fn (string $value): string => hash('sha256', $value);
        $reaction = $entity + ['target_type' => 'post', 'target_key' => $post, 'target_incarnation' => 1,
            'reaction_kind' => 'like', 'revision' => 1] + $dates;

        $rows = [
            'surface_instances' => $kernel + ['id' => $instance, 'lifecycle' => 'live', 'revision' => 1,
                'source_generation' => 1, 'privacy_generation' => 1] + $dates,
            'receipts' => ['id' => $id(), 'namespace' => 'p63', 'command_key' => $id(), 'actor_ref' => $actor,
                'actor_kind' => 'person', 'digest' => 'sha256:'.$digest($post),
                'guard_context' => json_encode(['surface' => ['host' => 'company:'.$company]], JSON_THROW_ON_ERROR)],
            'outbox' => $kernel + ['id' => $id(), 'source_generation' => '1', 'event_id' => $id(),
                'digest' => 'sha256:'.$digest($post), 'envelope' => '{}', 'deliveries' => '{}'],
            'tombstones' => array_replace($kernel, ['incarnation' => 2]) + [
                'surface_id' => $instance, 'max_revision' => 2, 'source_generation' => 1, 'deleted_at' => $now,
            ],
            'groups' => array_replace($entity, ['host_type' => 'group', 'host_key' => $company.':'.$group,
                'surface_kind' => 'flexcrm.group-feed']) + ['id' => $group, 'surface_digest' => $digest($group), 'name' => 'Group',
                'join_policy' => 'invite', 'revision' => 1, 'membership_generation' => 1] + $dates,
            'group_members' => ['id' => $id(), 'group_id' => $group, 'actor_ref' => $actor, 'actor_digest' => $digest($actor),
                'state' => 'active', 'revision' => 1] + $dates,
            'posts' => $entity + ['id' => $post, 'surface_digest' => $digest($instance), 'author_ref' => $actor,
                'revision' => 1, 'privacy_revision' => 1, 'visibility' => 'visible', 'publication_state' => 'published',
                'content_state' => 'retained', 'body' => 'Company material', 'media_refs' => '[]', 'audience' => '{}',
                'safety_generation' => 1, 'consent_generation' => 1, 'published_at' => $now] + $dates,
            'post_revisions' => ['id' => $id(), 'post_id' => $post, 'revision' => 1, 'actor_ref' => $actor, 'action' => 'create',
                'publication_state' => 'published', 'visibility' => 'visible', 'audience' => '{}', 'privacy_revision' => 1,
                'body' => 'Company material', 'media_refs' => '[]', 'created_at' => $now],
            'reactions' => $reaction + ['id' => $id(), 'identity_digest' => $digest('reaction:'.$post), 'active' => true, 'actor_ref' => $actor],
            'reaction_counts' => $reaction + ['id' => $id(), 'identity_digest' => $digest('count:'.$post), 'count' => 1],
        ];
        $probes = [];
        foreach ($rows as $name => $columns) {
            $db->table('feed.sck_'.$name)->insert($columns);
            $key = $name === 'tombstones' ? 'surface_id' : 'id';
            $probes[$name] = [$key, $columns[$key]];
        }

        return $probes;
    }
}

final class ErasureFixtureTarget implements TargetResolver, TargetWriteFence
{
    public function resolve(ActorContext $actor, SurfaceRef $surface, TargetRef $target): TargetResolution
    {
        $allowed = AudienceVerdict::allow('audience.allowed.contour_live');

        return new TargetResolution($surface, $target, $actor->installation, $allowed, $allowed,
            TargetLifecycle::Live, new Revision(1), 'fixture');
    }

    public function recheck(OperationHandle $handle, TargetResolution $resolved): AuthorizationDecision
    {
        return $handle->surface->equals($resolved->surface) && $handle->surface->host->equals($resolved->target->host)
            ? AuthorizationDecision::allow('fixture')
            : AuthorizationDecision::deny('fixture');
    }
}
