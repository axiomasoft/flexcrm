<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Wire;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Wire\{WireOperation, WireOutcome};
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * On-demand Wire client to Messenger for ensuring a Chatom discussion channel
 * bound to a published feed post.
 */
final readonly class EnsurePostChannelClient
{
    public const string OPERATION = 'messenger.channels.ensure_post_channel';
    public const string PATH = '/internal/v1/messenger/channels/ensure-post-channel';

    public function __construct(private FeedWireClient $wire) {}

    /**
     * @return array{channel_id:string,post_id:string}
     */
    public function ensure(FeedAccess $access, string $postId, string $idempotencyKey): array
    {
        $op = new WireOperation(self::OPERATION, 'POST', self::PATH, mutation: true);
        try {
            $result = $this->wire->call(
                $access,
                'messenger',
                $op,
                Uuid::uuid7()->toString(),
                $idempotencyKey,
                ['post_id' => $postId],
            );
            if ($result->outcome !== WireOutcome::Applied || !is_object($result->data) || !is_string($result->data->channel_id ?? null)) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'feed.discussion_unavailable', 'Discussion channel could not be ensured.');
            }

            return [
                'channel_id' => (string) $result->data->channel_id,
                'post_id' => $postId,
            ];
        } catch (DomainProblem $e) {
            throw $e;
        } catch (RuntimeException | \InvalidArgumentException) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.discussion_unavailable', 'Discussion channel service is unavailable.');
        }
    }
}
