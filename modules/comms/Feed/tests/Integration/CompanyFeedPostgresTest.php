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
            )), ['soc.post.create']);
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
