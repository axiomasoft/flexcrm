<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Feed;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Feed\Application\Queries\ReadPostPublishStatusQuery;
use FlexCrm\Modules\Feed\Application\Services\PostPublishCoordinator;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\PublicationSnapshotCipher;
use FlexCrm\Modules\Feed\Tests\Integration\FeedPostgresFixture;

require_once dirname(__DIR__, 5).'/modules/feed/Feed/tests/Support/FeedPostgresFixture.php';

final class PublicationRecoveryTest extends ServiceComponentTestCase
{
    public function testEnqueueIsIdempotentAndStatusDoesNotExposeCiphertextOrAllowForeignCompany(): void
    {
        $db = $this->runtimeConnection();
        $access = FeedPostgresFixture::access($db, ['soc.post.publish_company']);
        $foreign = FeedPostgresFixture::access($db, ['soc.post.publish_company']);

        $coordinator = $this->app->make(PostPublishCoordinator::class);
        $statusQuery = new ReadPostPublishStatusQuery(
            $this->app->make(\FlexCrm\Modules\Feed\Application\Ports\FeedTransaction::class),
            $this->app->make(\FlexCrm\Modules\Feed\Infrastructure\Repositories\PgPostPublishIntentRepository::class),
            new class implements \FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements {
                public function requireFeature(\FlexCrm\Modules\Feed\Domain\FeedAccess $access, string $feature): void {}

                public function limit(\FlexCrm\Modules\Feed\Domain\FeedAccess $access, string $metric): ?string
                {
                    return null;
                }
            },
        );

        $postId = FeedPostgresFixture::id();
        $key = 'f51-idem-'.bin2hex(random_bytes(8));
        $post = new FeedPost(
            $postId,
            'post',
            'Durable publication',
            'Encrypted intent body',
            'company.feed',
            $access->companyId(),
            null,
            false,
        );

        $first = $coordinator->enqueue($access, $post, $key);
        self::assertSame('pending', $first['state']);
        self::assertSame($postId, $first['post_id']);
        self::assertStringContainsString($first['operation_id'], $first['status_url']);

        // Replay with same idempotency key and same payload returns the same operation and postId.
        $replay = $coordinator->enqueue($access, $post, $key);
        self::assertSame($first['operation_id'], $replay['operation_id']);
        self::assertSame($first['post_id'], $replay['post_id']);

        // Status read returns state without exposing ciphertext or key version.
        $status = $statusQuery->handle($access, $first['operation_id']);
        self::assertSame($first['operation_id'], $status['operation_id']);
        self::assertSame($postId, $status['post_id']);
        self::assertArrayNotHasKey('payload_ciphertext', $status);
        self::assertArrayNotHasKey('payload_ciphertext_hex', $status);
        self::assertArrayNotHasKey('payload_key_version', $status);

        // Foreign company cannot read status of another company's publication intent.
        try {
            $statusQuery->handle($foreign, $first['operation_id']);
            self::fail('Foreign company was allowed to read publication status.');
        } catch (DomainProblem $problem) {
            self::assertSame('feed.publication_intent_not_found', $problem->errorCode);
        }

        // Different payload with the same idempotency key is rejected.
        $mutated = new FeedPost(
            FeedPostgresFixture::id(),
            'post',
            'Different title',
            'Encrypted intent body',
            'company.feed',
            $access->companyId(),
            null,
            false,
        );
        try {
            $coordinator->enqueue($access, $mutated, $key);
            self::fail('Mutated payload with reused idempotency key was accepted.');
        } catch (DomainProblem $problem) {
            self::assertSame('feed.idempotency_conflict', $problem->errorCode);
        }
    }

    public function testCipherBindsAadAndRejectsTampering(): void
    {
        $cipher = $this->app->make(PublicationSnapshotCipher::class);
        $accountId = FeedPostgresFixture::id();
        $originCompanyId = FeedPostgresFixture::id();
        $actorId = FeedPostgresFixture::id();
        $postId = FeedPostgresFixture::id();
        $digest = hash('sha256', 'payload');

        $encrypted = $cipher->encrypt(
            ['post' => ['title' => 'Secret']],
            $accountId,
            $originCompanyId,
            $originCompanyId,
            $actorId,
            'key-1',
            $postId,
            $digest,
        );

        $decrypted = $cipher->decrypt(
            $encrypted['ciphertext'],
            $encrypted['key_version'],
            $accountId,
            $originCompanyId,
            $originCompanyId,
            $actorId,
            'key-1',
            $postId,
            $digest,
        );
        self::assertSame('Secret', $decrypted['post']['title']);

        $this->expectException(\RuntimeException::class);
        $cipher->decrypt(
            $encrypted['ciphertext'],
            $encrypted['key_version'],
            $accountId,
            FeedPostgresFixture::id(), // tampered origin company
            $originCompanyId,
            $actorId,
            'key-1',
            $postId,
            $digest,
        );
    }
}
