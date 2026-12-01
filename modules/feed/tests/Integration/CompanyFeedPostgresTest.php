<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Integration;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Feed\Application\Services\PollService;
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Contracts\CompanyFeedStorePort;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Contracts\FeedStreamQueryPort;
use FlexCrm\Modules\Feed\Contracts\PollDefinition;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;

require_once __DIR__.'/../Support/FeedPostgresFixture.php';

#[Group('postgres')]
final class CompanyFeedPostgresTest extends ServiceComponentTestCase
{
    public function testRlsFiltersSearchAndCanonicalReadsAcrossCompanies(): void
    {
        $access = $this->scope();
        $other = $this->scope();
        $post = new FeedPost($this->id(), 'post', 'Company confidential', 'migrationfeedkeyword', 'company.feed',
            $access->scope->scopeId, null, false);
        $tx = $this->app->make(FeedTransaction::class);
        $store = $this->app->make(CompanyFeedStorePort::class);
        $stream = $this->app->make(FeedStreamQueryPort::class);
        self::assertSame($post->id, $tx->run($access->scope, fn () => $store->publish($access, $post)));
        self::assertSame([$post->id], array_keys($tx->run($access->scope, fn () => $store->readMany($access, [$post->id]))));
        self::assertSame([], $tx->run($other->scope, fn () => $store->readMany($other, [$post->id])));
        self::assertSame([], $tx->run($other->scope, fn () => $stream->search($other, 'migrationfeedkeyword', 20)));
        self::assertContains($post->id, array_column(
            $tx->run($access->scope, fn () => $stream->search($access, 'migrationfeedkeyword', 20)), 'post_id',
        ));
        self::assertSame('42501', $this->sqlState(fn () => $this->runtimeConnection()->select('SELECT 1 FROM crm.crm_timeline LIMIT 1')));
    }

    public function testSearchUsesAuthoritativeDepartmentAndGroupMembership(): void
    {
        $db = $this->runtimeConnection();
        $member = FeedPostgresFixture::access($db, []);
        $company = $member->companyId();
        $account = $member->accountId();
        $actor = $member->actorId();
        $outsider = FeedPostgresFixture::access($db, [], $company, account: $account);
        $otherCompany = FeedPostgresFixture::access($db, [], actor: $actor, account: $account);
        $department = $this->id();
        $group = $this->id();
        $deptPath = 'd_'.str_replace('-', '', $department);
        $companyPath = 'c_'.str_replace('-', '', $company);
        $keyword = 'f'.str_replace('-', '', $this->id());
        $admin = FeedPostgresFixture::connect($db, (string) getenv('TEST_PGUSERNAME'), admin: true);
        $admin->table('org.org_companies')->insert(['id' => $company, 'label' => $companyPath, 'path' => $companyPath,
            'name' => 'Feed search fixture', 'kind' => 'legal_entity']);
        $admin->table('org.org_users')->insert(['id' => $actor, 'full_name' => 'Feed search fixture', 'email' => $actor.'@example.test']);
        $admin->table('org.org_departments')->insert(['id' => $department, 'company_id' => $company, 'label' => $deptPath,
            'name' => 'Feed search fixture', 'path' => $deptPath]);
        $admin->table('org.org_department_members')->insert(['company_id' => $company, 'department_id' => $department, 'user_id' => $actor]);
        $now = $admin->raw('statement_timestamp()');
        $admin->table('social.sck_groups')->insert(['id' => $group, 'installation' => $account, 'panel' => 'flexcrm.social',
            'surface_kind' => 'flexcrm.group-feed', 'host_type' => 'group', 'host_key' => $company.':'.$group,
            'surface_incarnation' => 1, 'surface_digest' => hash('sha256', $group), 'name' => 'Feed search fixture',
            'join_policy' => 'invite', 'revision' => 1, 'membership_generation' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $admin->table('social.sck_group_members')->insert(['id' => $this->id(), 'group_id' => $group,
            'actor_ref' => 'user:'.$actor, 'actor_digest' => hash('sha256', $actor), 'state' => 'active', 'revision' => 1,
            'created_at' => $now, 'updated_at' => $now]);

        $ids = [];
        foreach ([
            ['company.feed', $company, null, null],
            ['dept.feed', $department, null, $deptPath],
            ['group.feed', $group, $group, null],
        ] as [$surface, $target, $groupId, $path]) {
            $id = $ids[] = $this->id();
            $meta = ['post_id' => $id, 'company_id' => $company, 'surface_kind' => $surface, 'kind' => 'post',
                'requires_ack' => false, 'author_id' => $actor, 'group_id' => $groupId, 'dept_path' => $path, 'published_at' => $now];
            $admin->table('social.feed_post_meta')->insert($meta + ['surface_target_id' => $target]);
            $admin->table('social.feed_stream_entries')->insert($meta + ['title' => $keyword]);
        }

        $tx = $this->app->make(FeedTransaction::class);
        $search = fn (FeedAccess $access): array => $tx->run($access->scope, fn (): array => $db->select(
            'SELECT post_id, pg_typeof(rank)::text AS rank_type FROM social.search_feed_ids_v1(?, ?)', [$keyword, 20], false,
        ));
        $matches = $search($member);
        self::assertEqualsCanonicalizing($ids, array_column($matches, 'post_id'));
        self::assertSame(['numeric', 'numeric', 'numeric'], array_column($matches, 'rank_type'));
        self::assertSame([$ids[0]], array_column($search($outsider), 'post_id'));
        self::assertSame([], $search($otherCompany));
        self::assertSame('42883', $this->sqlState(fn () => $tx->run($outsider->scope, fn () => $db->select(
            'SELECT post_id FROM social.search_feed_ids_v1(?, ARRAY[?::ext.ltree], ARRAY[?::uuid], ?)',
            [$keyword, $deptPath, $group, 20], false,
        ))));

        $admin->beginTransaction();
        try {
            $admin->insert(<<<'SQL'
                WITH inserted AS (
                    INSERT INTO social.feed_post_meta (company_id, surface_kind, surface_target_id, kind, author_id)
                    SELECT ?::uuid, 'company.feed', ?::uuid, 'post', ?::uuid FROM generate_series(1, 5000)
                    RETURNING post_id, company_id, surface_kind, kind, requires_ack, author_id, published_at
                )
                INSERT INTO social.feed_stream_entries
                    (post_id, company_id, surface_kind, kind, requires_ack, author_id, published_at, title)
                SELECT inserted.*, 'Unrelated search entry' FROM inserted
                SQL, [$company, $company, $actor]);
            $admin->statement('ANALYZE social.feed_stream_entries');
            $definition = $admin->scalar(<<<'SQL'
                SELECT prosrc FROM pg_catalog.pg_proc
                WHERE oid = 'social.search_feed_ids_v1(text,integer)'::regprocedure
                SQL, [], false);
            // PostgreSQL hides a SECURITY DEFINER SQL function's inner plan behind a Function Scan.
            $admin->statement('SET LOCAL ROLE org_tree_reader');
            $admin->statement('SET LOCAL search_path = pg_catalog, social, ext, pg_temp');
            $admin->statement('SET LOCAL enable_seqscan = off');
            $admin->selectOne("SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.actor_id', ?, true),
                set_config('flexcrm.visible_company_ids', ?, true)", [$account, $actor, '{'.$company.'}'], false);
            $plan = $admin->select('EXPLAIN (ANALYZE, COSTS OFF) '.str_replace(['p_query', 'p_limit'], ['?', '?'], $definition),
                [$keyword, $keyword, 20], false);
            self::assertStringContainsString('Bitmap Index Scan on feed_stream_search', implode("\n", array_column($plan, 'QUERY PLAN')));
        } finally {
            $admin->rollBack();
        }
    }

    public function testPollBallotSeparationAndConstraintFailuresUnderRuntimeRole(): void
    {
        $access = $this->scope();
        $company = $access->scope->scopeId;
        $post = new FeedPost($this->id(), 'poll', 'Anonymous poll', null, 'company.feed', $company, null, false);
        $poll = new PollDefinition($this->id(), 'Anonymous poll', ['One', 'Two'], true, false, false, 5, new DateTimeImmutable('+1 day'));
        $this->app->instance(FeedEntitlements::class, $this->createStub(FeedEntitlements::class));
        $service = $this->app->make(PollService::class);
        $tx = $this->app->make(FeedTransaction::class);
        $db = $this->runtimeConnection();
        self::assertSame('comms_social_runtime', $db->scalar('SELECT current_user'));
        self::assertSame($poll->id, $service->create($access, $post, $poll));
        $option = $tx->run($access->scope, fn () => $db->table('social.feed_poll_options')->where('poll_id', $poll->id)->value('option_id'));
        $service->vote($access, $poll->id, [$option]);

        $ballot = $tx->run($access->scope, fn () => $db->table('social.feed_poll_ballots')->where('poll_id', $poll->id)->first());
        self::assertNotNull($ballot);
        self::assertSame(4, Uuid::fromString($ballot->ballot_id)->getFields()->getVersion());
        self::assertFalse(property_exists($ballot, 'user_id'));
        self::assertSame(['results_suppressed' => true, 'vote_count' => null, 'options' => null], $service->results($access, $poll->id));
        self::assertSame('23514', $this->sqlState(fn () => $tx->run($access->scope, fn () => $db->insert(
            'INSERT INTO social.feed_poll_public_votes (poll_id, company_id, option_id, user_id) VALUES (?, ?, ?, ?)',
            [$poll->id, $company, $option, $access->scope->actorId],
        ))));
        self::assertSame('23514', $this->sqlState(fn () => $tx->run($access->scope, fn () => $db->insert(
            "INSERT INTO social.feed_post_meta (company_id, surface_kind, surface_target_id, kind, requires_ack, author_id)
             VALUES (?, 'company.feed', ?, 'post', true, ?)",
            [$company, $company, $access->scope->actorId],
        ))));
        foreach ([3, 4] as $minimum) {
            $freshPost = new FeedPost($this->id(), 'poll', 'Poll constraint probe', null, 'company.feed', $company, null, false);
            self::assertSame('23514', $this->sqlState(fn () => $tx->run($access->scope, function () use ($access, $db, $freshPost, $minimum, $company): void {
                $this->app->make(CompanyFeedStorePort::class)->publish($access, $freshPost);
                $db->insert("INSERT INTO social.feed_polls (post_id, company_id, question, is_anonymous, k_anonymity_min, closes_at)
                    VALUES (?, ?, 'Question', true, ?, statement_timestamp() + interval '1 day')", [$freshPost->id, $company, $minimum]);
            })));
        }
    }

    private function scope(): FeedAccess
    {
        $db = $this->runtimeConnection();
        self::assertGreaterThanOrEqual(190000, (int) $db->scalar('SHOW server_version_num'));
        $binding = $db->selectOne('SELECT * FROM public.tenant_binding WHERE singleton');
        self::assertNotNull($binding);
        $company = $this->id();

        return new FeedAccess(new ScopeContext('flexcrm', $binding->owner_id === 'tenant-postgres'
            && Uuid::isValid(substr($binding->resource_ref, -36)) ? substr($binding->resource_ref, -36) : $this->id(),
            $binding->incarnation, $company, ScopeMode::Scoped, [$company], $this->id(), $this->id(),
            SchemaSearchPath::from(['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                $binding->resource_ref, $binding->incarnation, $binding->recovery_generation, $binding->protocol, $binding->owner_id,
            )), ['soc.post.create', 'soc.poll.vote']);
    }

    private function id(): string
    {
        return Uuid::uuid7()->toString();
    }

    private function sqlState(callable $query): string
    {
        try {
            $query();
        } catch (QueryException $error) {
            return (string) ($error->errorInfo[0] ?? '');
        }
        self::fail('PostgreSQL accepted a write or read expected to fail.');
    }
}
