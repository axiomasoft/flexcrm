<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\MentionFanOutJob;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclCache;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAuthorityResolver;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityCapabilityVerifier;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityDiscussionEvents;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityMessageSearch;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntitySubscriptions;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionFanOutQueue;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionNotifications;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionRecipientDirectory;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\OmnichannelIngressQueue;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\OmnichannelMessages;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\ProcessOmnichannelWebhook;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\TelegramRateLimiter;
use FlexCrm\Modules\Messenger\Application\Ports\SpaceChatGateway;
use FlexCrm\Modules\Messenger\Infrastructure\Access\AdmittedMentionRecipients;
use FlexCrm\Modules\Messenger\Infrastructure\Access\SignedEntityCapability;
use FlexCrm\Modules\Messenger\Infrastructure\Access\WireEntityAclAuthority;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\PgMemberlessChat;
use FlexCrm\Modules\Messenger\Infrastructure\Queue\QueuedMentionFanOut;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions\PgEntityChannelRepository;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions\PgEntityDiscussionEvents;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions\PgEntityMessageSearch;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions\PgEntitySubscriptions;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions\RedisEntityAclCache;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions\RedisMentionNotifications;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\Omnichannel\PgOmnichannelMessages;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\Omnichannel\QueuedOmnichannelIngress;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\Omnichannel\RedisTelegramRateLimiter;
use FlexCrm\Modules\Messenger\Infrastructure\Wire\WireEntityAuthorityClient;
use FlexCrm\Modules\Messenger\Presentation\Http\EntityDiscussions\EntityDiscussionRoutes;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class EntityDiscussionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([
            EntityAclAuthority::class => static fn ($app) => WireEntityAclAuthority::fromEnvironment($app->make(DatabaseManager::class)),
            EntityAuthorityResolver::class => static fn ($app) => WireEntityAuthorityClient::fromEnvironment($app->make(DatabaseManager::class)),
            EntityAclCache::class => RedisEntityAclCache::class, EntityCapabilityVerifier::class => SignedEntityCapability::class,
            EntityChannelRepository::class => PgEntityChannelRepository::class, EntitySubscriptions::class => PgEntitySubscriptions::class,
            EntityDiscussionEvents::class => PgEntityDiscussionEvents::class, EntityMessageSearch::class => PgEntityMessageSearch::class,
            SpaceChatGateway::class => PgMemberlessChat::class, OmnichannelMessages::class => PgOmnichannelMessages::class,
            MentionFanOutQueue::class => QueuedMentionFanOut::class, MentionRecipientDirectory::class => AdmittedMentionRecipients::class,
            MentionNotifications::class => RedisMentionNotifications::class, OmnichannelIngressQueue::class => QueuedOmnichannelIngress::class,
            TelegramRateLimiter::class => RedisTelegramRateLimiter::class,
        ] as $port => $adapter) {
            $this->app->bindIf($port, $adapter);
        }
        $this->app->when(SignedEntityCapability::class)->needs(FileSecrets::class)->give(
            static fn () => new FileSecrets((string) (getenv('COMMS_ENTITY_CAP_KEY_DIR') ?: '/run/secrets/comms/acl')),
        );
    }

    public function boot(Router $router, QueueRegistry $queue): void
    {
        $queue->register(QueuedMentionFanOut::TYPE, fn (array $payload) => QueuedMentionFanOut::run($payload, $this->app->make(MentionFanOutJob::class)));
        $queue->register(QueuedOmnichannelIngress::TYPE, $this->handleOmnichannelIngress(...));
        if ($this->app instanceof Application && !$this->app->routesAreCached()) {
            EntityDiscussionRoutes::register($router);
        }
    }

    /** @param array<string, mixed> $payload */
    private function handleOmnichannelIngress(array $payload): void
    {
        $body = base64_decode((string) ($payload['body_base64'] ?? ''), true);
        if ($body === false) {
            throw new \InvalidArgumentException('Malformed webhook queue envelope.');
        }
        $this->app->make(ProcessOmnichannelWebhook::class)->handle($payload['provider'], $payload['binding_key'], $payload['delivery_id'], $body);
    }
}
