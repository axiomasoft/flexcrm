<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Integration;

use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Contracts\CompanyFeedStorePort;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Presentation\Http\FeedPrincipal;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

require_once __DIR__.'/../Support/FeedPostgresFixture.php';

#[Group('postgres')]
final class RequiresAckConcurrencyTest extends ServiceComponentTestCase
{
    public function testTwentyConcurrentPostsAcknowledgeOneTime(): void
    {
        self::assertTrue(function_exists('pcntl_fork'), 'PCNTL is required for acknowledgement qualification.');
        $db = $this->runtimeConnection();
        $access = FeedPostgresFixture::access($db, ['soc.post.acknowledge']);
        $post = new FeedPost(FeedPostgresFixture::id(), 'announcement', 'Concurrent acknowledgement', null,
            'company.feed', $access->companyId(), null, true);
        $tx = $this->app->make(FeedTransaction::class);
        $tx->run($access->scope, function () use ($access, $db, $post): void {
            $this->app->make(CompanyFeedStorePort::class)->publish($access, $post);
            $db->table('social.feed_announcement_targets')->insert([
                'post_id' => $post->id, 'company_id' => $access->companyId(), 'user_id' => $access->actorId(),
            ]);
        });
        $this->app->instance(FeedEntitlements::class, $this->createStub(FeedEntitlements::class));
        $this->app->instance(FeedPrincipal::class, new FeedPrincipal(static fn () => $access));
        $this->app->make(DatabaseManager::class)->purge('pgsql');

        $workers = [];
        for ($i = 0; $i < 20; ++$i) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            self::assertIsArray($pair);
            [$parent, $child] = $pair;
            $pid = pcntl_fork();
            self::assertGreaterThanOrEqual(0, $pid);
            if ($pid === 0) {
                fclose($parent);
                foreach ($workers as $inherited) {
                    fclose($inherited);
                }
                try {
                    if (fread($child, 1) !== '1') {
                        exit(2);
                    }
                    $response = $this->postJson('/api/v1/feed/posts/'.$post->id.'/ack')->assertOk()->json();
                    exit($response['newly_acknowledged'] === true ? 10 : 0);
                } catch (Throwable $failure) {
                    fwrite(STDERR, $failure->getMessage().PHP_EOL);
                    exit(1);
                }
            }
            fclose($child);
            $workers[$pid] = $parent;
        }
        foreach ($workers as $signal) {
            fwrite($signal, '1');
            fclose($signal);
        }
        $statuses = [];
        foreach (array_keys($workers) as $pid) {
            self::assertSame($pid, pcntl_waitpid($pid, $status));
            $statuses[] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
        }
        sort($statuses);
        self::assertSame([...array_fill(0, 19, 0), 10], $statuses);

        $db = $this->runtimeConnection();
        self::assertSame(1, $tx->run($access->scope, fn (): int => $db->table('social.feed_announcements_ack')
            ->where('post_id', $post->id)->count()));
        self::assertSame(1, (int) FeedPostgresFixture::connect($db, (string) getenv('TEST_PGUSERNAME'), admin: true)->scalar(
            "SELECT count(*) FROM integration.events WHERE event_type = 'soc.post.acknowledged'
              AND stream_key = ?", ['soc:post:'.$post->id], false,
        ));
        self::assertSame(0, (int) $db->scalar(
            "SELECT pg_catalog.pg_stat_get_dead_tuples('social.feed_announcements_ack'::regclass)", [], false,
        ));
    }
}
