<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Feed;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Feed\Application\Actions\{
    AcknowledgeAnnouncementAction,
    ClosePollAction,
    ReadPostOutcomeAction,
    VoteFeedPollAction,
};
use FlexCrm\Modules\Feed\Application\Dto\VoteFeedPollInput;
use FlexCrm\Modules\Feed\Application\Dtos\ReadPostOutcomeInput;
use FlexCrm\Modules\Feed\Application\Ports\{AnnouncementTargets, FeedEntitlements, FeedEvents, FeedPublication, FeedTransaction, PollKeyCipher, Polls};
use FlexCrm\Modules\Feed\Application\Services\PollService;
use FlexCrm\Modules\Feed\Contracts\{CompanyFeedStore, FeedContext, FeedPost, PollDefinition};
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\{FeedDatabase, PgPolls};
use FlexCrm\Modules\Feed\Tests\Integration\FeedPostgresFixture;
use FlexCrm\Sdk\Operations\OperationContext;

require_once dirname(__DIR__, 5).'/modules/feed/Feed/tests/Support/FeedPostgresFixture.php';

final class ReadPostOutcomeTest extends ServiceComponentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(FeedEntitlements::class, new class implements FeedEntitlements {
            public function requireFeature(FeedAccess $access, string $feature): void {}

            public function limit(FeedAccess $access, string $metric): ?string
            {
                return '50';
            }
        });
        $tx = $this->app->make(FeedTransaction::class);
        $publication = $this->app->make(FeedPublication::class);
        $this->app->instance(CompanyFeedStore::class, new class($tx, $publication) implements CompanyFeedStore {
            public function __construct(
                private readonly FeedTransaction $tx,
                private readonly FeedPublication $publication,
            ) {}

            public function driver(): string
            {
                return 'sockit';
            }

            public function readMany(FeedContext $access, array $postIds): array
            {
                return [];
            }

            public function publish(FeedContext $access, FeedPost $post): string
            {
                assert($access instanceof FeedAccess);
                $this->tx->run($access->scope, function () use ($access, $post): void {
                    $this->publication->add($access, $post, 'sockit', FeedPostgresFixture::id(), null);
                });

                return $post->id;
            }
        });
    }

    public function testUnifiedOutcomeSeparatesReadCommentAndExplicitAckWithReportAcl(): void
    {
        $db = $this->runtimeConnection();
        $author = FeedPostgresFixture::access($db, ['soc.post.publish_company', 'soc.post.acknowledge']);
        $reader = FeedPostgresFixture::access($db, ['soc.post.acknowledge'], company: $author->companyId());

        $tx = $this->app->make(FeedTransaction::class);
        $publication = $this->app->make(FeedPublication::class);
        $ackAction = $this->app->make(AcknowledgeAnnouncementAction::class);
        $outcomeAction = $this->app->make(ReadPostOutcomeAction::class);

        $postId = FeedPostgresFixture::id();
        $post = new FeedPost(
            $postId,
            'announcement',
            'Важное объявление F5.2',
            'Ознакомьтесь с регламентом.',
            'company.feed',
            $author->companyId(),
            null,
            true,
            false,
            new DateTimeImmutable('+3 days'),
        );

        $tx->run($author->scope, static function () use ($db, $publication, $author, $reader, $post, $postId): void {
            $publication->add($author, $post, 'sockit', FeedPostgresFixture::id(), null);
            $db->table('feed.feed_announcement_targets')->insert([
                'post_id' => $postId,
                'company_id' => $author->companyId(),
                'user_id' => $reader->actorId(),
                'status' => 'pending',
            ]);
        });

        // Reader reads outcome before explicit ack: ack is still false, ack_report is hidden (null).
        $beforeAck = $outcomeAction->handle($reader, new ReadPostOutcomeInput($postId));
        self::assertSame($postId, $beforeAck['post_id']);
        self::assertSame('announcement', $beforeAck['kind']);
        self::assertSame(0, $beforeAck['comments_count']);
        self::assertTrue($beforeAck['requires_ack']);
        self::assertFalse($beforeAck['acknowledged_by_actor']);
        self::assertNull($beforeAck['actor_acknowledged_at']);
        self::assertNull($beforeAck['ack_report']);

        // Explicit acknowledgement by reader (recorded in feed.feed_announcements_ack).
        $tx->run($reader->scope, static function () use ($db, $postId, $reader): void {
            $db->table('feed.feed_announcements_ack')->insert([
                'post_id' => $postId,
                'company_id' => $reader->companyId(),
                'user_id' => $reader->actorId(),
            ]);
        });

        // Reader still cannot see ack_report, but sees own acknowledged_by_actor = true.
        $afterAckReader = $outcomeAction->handle($reader, new ReadPostOutcomeInput($postId));
        self::assertTrue($afterAckReader['acknowledged_by_actor']);
        self::assertNotNull($afterAckReader['actor_acknowledged_at']);
        self::assertNull($afterAckReader['ack_report']);

        // Author / admin sees full ack_report.
        $afterAckAuthor = $outcomeAction->handle($author, new ReadPostOutcomeInput($postId));
        self::assertIsArray($afterAckAuthor['ack_report']);
        self::assertSame(1, $afterAckAuthor['ack_report']['total_targets']);
    }

    public function testAnonymousPollVoteChangeReplacesBallotAndRejectsWithoutPollService(): void
    {
        $db = $this->runtimeConnection();
        $owner = FeedPostgresFixture::access($db, ['soc.post.create', 'soc.poll.vote']);
        $pollService = $this->app->make(PollService::class);
        $outcomeAction = $this->app->make(ReadPostOutcomeAction::class);
        $tx = $this->app->make(FeedTransaction::class);

        $postId = FeedPostgresFixture::id();
        $pollId = FeedPostgresFixture::id();
        $post = new FeedPost($postId, 'poll', 'Анонимный опрос', null, 'company.feed', $owner->companyId(), null, false);
        $poll = new PollDefinition(
            $pollId,
            'Анонимный опрос',
            ['Вариант А', 'Вариант Б'],
            anonymous: true,
            multiple: false,
            changeable: true,
            minimum: 5,
            closesAt: new DateTimeImmutable('+2 days'),
        );

        $createdPollId = $pollService->create($owner, $post, $poll);
        self::assertSame($pollId, $createdPollId);

        $optionIds = $tx->run($owner->scope, static function () use ($db, $pollId): array {
            return array_map(
                static fn (object $row): string => (string) $row->option_id,
                $db->select('SELECT option_id FROM feed.feed_poll_options WHERE poll_id = ? ORDER BY position', [$pollId], false),
            );
        });
        self::assertCount(2, $optionIds);

        // Vote for option A, then change vote to option B.
        $pollService->vote($owner, $pollId, [$optionIds[0]]);
        $pollService->vote($owner, $pollId, [$optionIds[1]]);

        // Verify only 1 ballot exists (replaced, not duplicated) and it points to option B.
        $ballots = $tx->run($owner->scope, static function () use ($db, $pollId): array {
            return $db->select('SELECT option_id, ballot_token_hash IS NOT NULL AS has_token FROM feed.feed_poll_ballots WHERE poll_id = ?', [$pollId], false);
        });
        self::assertCount(1, $ballots);
        self::assertSame($optionIds[1], (string) $ballots[0]->option_id);
        self::assertTrue($ballots[0]->has_token);

        // Unified outcome suppresses results below k-anonymity threshold and never exposes ballot_token_hash or actor ID.
        $outcome = $outcomeAction->handle($owner, new ReadPostOutcomeInput($postId));
        self::assertIsArray($outcome['poll']);
        self::assertTrue($outcome['poll']['results_suppressed']);
        self::assertNull($outcome['poll']['vote_count']);
        self::assertNull($outcome['poll']['options']);
        $encoded = json_encode($outcome, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('ballot_token_hash', $encoded);
        self::assertStringNotContainsString($owner->actorId(), $encoded);

        // VoteFeedPollAction without PollService MUST reject before any DB write.
        $actionWithoutService = new VoteFeedPollAction($this->app->make(Polls::class), null);
        $ctx = (new \ReflectionClass(OperationContext::class))->newInstanceWithoutConstructor();

        try {
            $_ = $actionWithoutService->execute(new VoteFeedPollInput($pollId, $optionIds[0]), $ctx);
            self::fail('Expected VoteFeedPollAction to reject when PollService is unavailable.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::Unavailable, $e->category);
            self::assertSame('feed.poll_service_unavailable', $e->errorCode);
        }
    }

    public function testManualClosePollEnforcesCasCleanupIdempotencyAndBlocksFurtherVotes(): void
    {
        $db = $this->runtimeConnection();
        $owner = FeedPostgresFixture::access($db, ['soc.post.create', 'soc.poll.vote']);
        $otherUser = FeedPostgresFixture::access($db, ['soc.poll.vote'], company: $owner->companyId());

        $pollService = $this->app->make(PollService::class);
        $closeAction = $this->app->make(ClosePollAction::class);
        $tx = $this->app->make(FeedTransaction::class);
        $dbManager = $this->app->make(\Illuminate\Database\DatabaseManager::class);
        $switchRole = function (string $role) use ($dbManager): void {
            $this->app['config']->set('database.connections.pgsql.username', $role);
            $this->app['config']->set('database.connections.pgsql.password', getenv('FLEXCRM_DB_PASSWORD_'.strtoupper($role)) ?: '');
            $dbManager->purge('pgsql');
        };

        $postId = FeedPostgresFixture::id();
        $pollId = FeedPostgresFixture::id();
        $post = new FeedPost($postId, 'poll', 'Закрываемый опрос', null, 'company.feed', $owner->companyId(), null, false);
        $poll = new PollDefinition(
            $pollId,
            'Закрываемый опрос',
            ['Да', 'Нет'],
            anonymous: true,
            multiple: false,
            changeable: true,
            minimum: 5,
            closesAt: new DateTimeImmutable('+2 days'),
        );

        $pollService->create($owner, $post, $poll);
        $optionId = $tx->run($owner->scope, static function () use ($db, $pollId): string {
            return (string) $db->scalar('SELECT option_id FROM feed.feed_poll_options WHERE poll_id = ? ORDER BY position LIMIT 1', [$pollId], false);
        });
        $pollService->vote($owner, $pollId, [$optionId]);

        // 1. expectedState=closed must fail with 422 Validation before CAS.
        try {
            $closeAction->handle($owner, $pollId, 'closed', 'key-invalid');
            self::fail('Expected Validation problem for expectedState=closed.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::Validation, $e->category);
            self::assertSame('feed.invalid_expected_state', $e->errorCode);
        }

        // 2. Non-owner cannot close the poll.
        try {
            $closeAction->handle($otherUser, $pollId, 'open', 'key-other');
            self::fail('Expected Authorization problem for non-owner close.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::Authorization, $e->category);
            self::assertSame('feed.poll_close_denied', $e->errorCode);
        }

        // 3. Owner closes poll with idempotency key K1 (executed under feed_worker role).
        $switchRole('feed_worker');
        try {
            $closed = $closeAction->handle($owner, $pollId, 'open', 'key-close-1');
            self::assertSame('closed', $closed['state']);
            self::assertNotEmpty($closed['closed_at']);

            foreach ([$otherUser, new FeedAccess($owner->scope, ['soc.poll.vote'])] as $unauthorized) {
                try {
                    $closeAction->handle($unauthorized, $pollId, 'open', 'key-close-1');
                    self::fail('Knowing the original receipt key must not bypass current authorization.');
                } catch (DomainProblem $e) {
                    self::assertSame('feed.poll_close_denied', $e->errorCode);
                }
            }

            // Replay after resolving a fresh action and reconnecting to the database.
            $switchRole('feed_worker');
            $replay = $this->app->make(ClosePollAction::class)->handle($owner, $pollId, 'open', 'key-close-1');
            self::assertSame($closed['closed_at'], $replay['closed_at']);

            // 6. New idempotency key K2 on already-closed poll returns 409 Conflict.
            try {
                $closeAction->handle($owner, $pollId, 'open', 'key-close-2');
                self::fail('Expected Conflict problem for new key on closed poll.');
            } catch (DomainProblem $e) {
                self::assertSame(ProblemCategory::Conflict, $e->category);
                self::assertSame('feed.poll_closed', $e->errorCode);
            }
        } finally {
            $switchRole('feed_runtime');
        }

        // 4. Poll is closed, ephemeral key is destroyed, and ballot_token_hash is cleared.
        $db = $dbManager->connection('pgsql');
        $tx->run($owner->scope, static function () use ($db, $pollId): void {
            $pollRow = $db->selectOne('SELECT closed_at IS NOT NULL AS is_closed FROM feed.feed_polls WHERE poll_id = ?', [$pollId], false);
            self::assertTrue($pollRow->is_closed);

            $keyRow = $db->selectOne('SELECT ciphertext IS NULL AS wiped, destroyed_at IS NOT NULL AS destroyed FROM feed.feed_poll_ephemeral_keys WHERE poll_id = ?', [$pollId], false);
            self::assertTrue($keyRow->wiped);
            self::assertTrue($keyRow->destroyed);

            $remainingTokens = (int) $db->scalar('SELECT count(*) FROM feed.feed_poll_ballots WHERE poll_id = ? AND ballot_token_hash IS NOT NULL', [$pollId], false);
            self::assertSame(0, $remainingTokens);
        });

        // 7. Voting after close is rejected with 409 Conflict.
        try {
            $pollService->vote($otherUser, $pollId, [$optionId]);
            self::fail('Expected Conflict problem when voting on closed poll.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::Conflict, $e->category);
            self::assertSame('feed.poll_closed', $e->errorCode);
        }
    }
}
