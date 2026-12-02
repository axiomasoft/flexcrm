<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Integration;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Feed\Application\Ports\{FeedEntitlements, FeedTransaction, PollKeyCipher, Polls};
use FlexCrm\Modules\Feed\Application\Services\PollService;
use FlexCrm\Modules\Feed\Contracts\{FeedPost, PollDefinition};
use FlexCrm\Modules\Feed\Presentation\Http\FeedPrincipal;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/../Support/FeedPostgresFixture.php';

#[Group('postgres')]
final class AnonymousPollSurfacesPostgresTest extends ServiceComponentTestCase
{
    public function testRestAndMcpRejectFloorsBelowFiveAndRestRejectsRequiredAckOnRegularPosts(): void
    {
        $access = FeedPostgresFixture::access($this->runtimeConnection(), ['soc.post.create', 'soc.post.publish_company']);
        $this->app->instance(FeedPrincipal::class, new FeedPrincipal(static fn () => $access));
        $input = ['question' => 'Choose', 'options' => ['One', 'Two'], 'is_anonymous' => true,
            'closes_at' => (new DateTimeImmutable('+1 day'))->format(DATE_ATOM)];
        foreach ([3, 4] as $minimum) {
            $arguments = $input + ['k_anonymity_min' => $minimum];
            $this->postJson('/api/v1/polls', $arguments)->assertUnprocessable()->assertJsonValidationErrors('k_anonymity_min');
            try {
                new PollDefinition(FeedPostgresFixture::id(), $arguments['question'], $arguments['options'], true, false, false, $minimum, new DateTimeImmutable('+1 day'));
                self::fail('PollDefinition accepted an anonymity floor below five.');
            } catch (DomainProblem $error) {
                self::assertSame(422, $error->httpStatus());
                self::assertSame('feed.invalid_poll_anonymity_minimum', $error->errorCode);
            }
        }
        $this->postJson('/api/v1/feed/posts', ['kind' => 'post', 'title' => 'Ordinary post', 'requires_ack' => true])
            ->assertUnprocessable();
    }

    public function testPollThresholdOptionsAndAnonymousEnvelopeAcrossRestAndMcp(): void
    {
        $db = $this->runtimeConnection();
        $author = FeedPostgresFixture::access($db, ['soc.post.create']);
        $company = $author->companyId();
        $account = $author->accountId();
        $owner = FeedPostgresFixture::access($db, [], $company, roleSlug: 'company_owner', account: $account);
        $entitlements = $this->createStub(FeedEntitlements::class);
        $entitlements->method('limit')->willReturn('50', '20');
        $this->app->instance(FeedEntitlements::class, $entitlements);
        $this->app->instance(PollKeyCipher::class, $this->keyCipher());
        $service = $this->app->make(PollService::class);
        $tx = $this->app->make(FeedTransaction::class);
        $post = new FeedPost(FeedPostgresFixture::id(), 'poll', 'Anonymous poll', null, 'company.feed', $company, null, false);
        $poll = $this->poll(50);
        self::assertSame($poll->id, $service->create($author, $post, $poll));
        $options = $tx->run($author->scope, fn () => $db->table('social.feed_poll_options')
            ->where('poll_id', $poll->id)->orderBy('position')->get());
        self::assertSame(range(1, 50), $options->pluck('position')->all());
        $overCap = new FeedPost(FeedPostgresFixture::id(), 'poll', 'Capped poll', null, 'company.feed', $company, null, false);
        try {
            $service->create($author, $overCap, $this->poll(21));
            self::fail('Plan capped at 20 accepted 21 options.');
        } catch (DomainProblem $error) {
            self::assertSame('feed.poll_options_quota_exceeded', $error->errorCode);
        }
        self::assertFalse($tx->run($author->scope, fn (): bool => $db->table('social.feed_post_meta')
            ->where('post_id', $overCap->id)->exists()));

        $option = $options[0]->option_id;
        $voters = [];
        for ($count = 1; $count <= 5; ++$count) {
            $voter = FeedPostgresFixture::access($db, ['soc.poll.vote'], $company, account: $account);
            $voters[] = $voter->actorId();
            $service->vote($voter, $poll->id, [$option]);
            if ($count >= 4) {
                foreach ([$author, $owner] as $viewer) {
                    $this->app->instance(FeedPrincipal::class, new FeedPrincipal(static fn () => $viewer));
                    $rest = $this->getJson('/api/v1/polls/'.$poll->id.'/results')->assertOk()->json();
                    $serviceResults = $service->results($viewer, $poll->id);
                    self::assertSame($serviceResults, $rest);
                    self::assertSame($count === 4, $rest['results_suppressed']);
                    self::assertSame($count === 4 ? null : 5, $rest['vote_count']);
                    self::assertSame($count === 4 ? null : 5, $rest['options'][0]['votes'] ?? null);
                }
            }
        }

        $admin = FeedPostgresFixture::connect($db, (string) getenv('TEST_PGUSERNAME'), admin: true);
        $events = $admin->table('integration.events')->where('event_type', 'soc.poll.voted')->where('stream_key', 'soc:poll:'.$poll->id)->get();
        self::assertCount(5, $events);
        foreach ($events as $event) {
            self::assertSame('anonymous', $event->actor_type);
            foreach (['actor_id', 'active_role_id', 'traceparent', 'causation_id', 'correlation_id'] as $field) {
                self::assertNull($event->$field, $field);
            }
            $payload = json_decode($event->payload_jcs, true, flags: JSON_THROW_ON_ERROR);
            $keys = array_keys($payload);
            sort($keys);
            self::assertSame(['company_id', 'is_anonymous', 'poll_id', 'total_voters_gte_k'], $keys);
            self::assertSame([], json_decode($event->headers_json, true, flags: JSON_THROW_ON_ERROR));
            foreach ([...$voters, $option] as $secret) {
                self::assertStringNotContainsString($secret, json_encode($event, JSON_THROW_ON_ERROR));
            }
        }

        $ballots = $admin->table('social.feed_poll_ballots')->where('poll_id', $poll->id);
        self::assertSame(5, $ballots->whereNotNull('ballot_token_hash')->count());
        $key = $admin->table('social.feed_poll_ephemeral_keys')->where('poll_id', $poll->id);
        self::assertNotNull($key->selectRaw("encode(ciphertext, 'hex') AS ciphertext")->first()->ciphertext);
        $admin->table('social.feed_polls')->where('poll_id', $poll->id)->update(['closes_at' => $admin->raw('statement_timestamp()')]);

        $manager = $this->app->make(DatabaseManager::class);
        $config = $this->app->make('config');
        $initial = $config->get('database.connections.pgsql');
        try {
            $manager->purge('pgsql');
            $config->set('database.connections.pgsql', array_replace($initial, ['username' => 'comms_social_worker',
                'password' => getenv('FLEXCRM_DB_PASSWORD_COMMS_SOCIAL_WORKER')]));
            $worker = $manager->connection('pgsql');
            self::assertSame('comms_social_worker', $worker->scalar('SELECT current_user'));
            self::assertGreaterThanOrEqual(1, $tx->run($author->scope, fn (): int => $this->app->make(Polls::class)->closeDue(100)));
        } finally {
            $manager->purge('pgsql');
            $config->set('database.connections.pgsql', $initial);
        }
        self::assertSame(0, $ballots->count());
        self::assertSame(5, $admin->table('social.feed_poll_ballots')->where('poll_id', $poll->id)->count());
        $destroyed = $key->addSelect('destroyed_at')->first();
        self::assertNull($destroyed->ciphertext);
        self::assertNotNull($destroyed->destroyed_at);
    }

    private function poll(int $options): PollDefinition
    {
        return new PollDefinition(FeedPostgresFixture::id(), 'Choose',
            array_map(static fn (int $number): string => 'Option '.$number, range(1, $options)),
            true, false, true, 5, new DateTimeImmutable('+1 day'));
    }

    private function keyCipher(): PollKeyCipher
    {
        return new \FlexCrm\Modules\Feed\Infrastructure\LaravelPollKeyCipher(
            new \Illuminate\Encryption\Encrypter(random_bytes(32), 'AES-256-CBC'),
        );
    }
}
