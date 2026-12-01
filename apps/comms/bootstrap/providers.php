<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Poll\PollServiceProvider;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\WebhooksServiceProvider;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\PolicyEpochDriftException;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Audit\Infrastructure\EventsAuditServiceProvider;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditActiveSession;
use FlexCrm\Modules\Audit\Infrastructure\Security\PgAuditEpochFence;
use FlexCrm\Modules\Feed\CompanyFeedServiceProvider;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\Outbox\FeedEventConsumer;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\SocKitBindings;
use FlexCrm\Modules\Feed\Presentation\Console\ConsumeFeedEventsCommand;
use FlexCrm\Modules\Feed\Presentation\Http\FeedPrincipal;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\EntityDiscussionsServiceProvider;
use FlexCrm\Modules\Messenger\Infrastructure\Realtime\FlexCrmChannelNamer;
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\KnowKitErasureReceiptConsumer;
use FlexCrm\Modules\Messenger\MessengerServiceProvider;
use FlexCrm\Modules\Notifications\Application\Ports\ChannelVersions;
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use FlexCrm\Modules\Notifications\Infrastructure\NotificationsServiceProvider;
use FlexCrm\Modules\Notifications\Infrastructure\Outbox\CommsEventConsumer;
use FlexCrm\Modules\Notifications\Infrastructure\Outbox\NotificationEvents;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\NotificationWireAdmission;
use FlexCrm\Modules\Notifications\Presentation\Console\ConsumeCommsEventsCommand;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Laravel\Reverb\ApplicationManagerServiceProvider;
use Laravel\Reverb\ReverbServiceProvider;

// The cell's locked Composer manifest does not yet include the Audit module.
require_once dirname(__DIR__, 3).'/modules/comms/Audit/src/autoload.php';

app()->bindIf(FeedPrincipal::class, static fn (): FeedPrincipal => new FeedPrincipal(
    static function (Request $request): ?FeedAccess {
        $admitted = $request->attributes->get(MessengerAccess::class);

        return $admitted instanceof MessengerAccess
            ? new FeedAccess($admitted->scope, $admitted->capabilities, $admitted->wireClaims)
            : null;
    },
));

app()->singleton(FlexCrmChannelNamer::class, static fn (Application $app) => new FlexCrmChannelNamer(
    $app->make(TenantContext::class), static function (string $space, string $channel) use ($app): ?int {
        $versions = $app->make(ChannelVersions::class);
        if ($app->make('db')->connection('pgsql')->transactionLevel() === 1) {
            return $versions->current($space, $channel);
        }
        $access = $app->bound('request')
            ? $app->make('request')->attributes->get(MessengerAccess::class)
            : null;

        return $access instanceof MessengerAccess
            ? $app->make(MessengerTransaction::class)->run($access->scope, fn () => $versions->current($space, $channel))
            : null;
    },
));
app()->alias(FlexCrmChannelNamer::class, RealtimeChannelNames::class);
app()->booting(static fn (Application $app) => $app->alias(FlexCrmChannelNamer::class, ChannelNamer::class));
app()->booted(static function (Application $app): void {
    $register = require $app->basePath('routes/channels.php');
    $register($app, $app->make('router'));
});

app()->bind(ConsumeFeedEventsCommand::class, ConsumeCommsEventsCommand::class);
app()->bind(CommsEventConsumer::class, static fn (Application $app) => new CommsEventConsumer(
    $app->make(NotificationEvents::class), $app->make(FeedEventConsumer::class),
    $app->make(KnowKitErasureReceiptConsumer::class),
));
app()->bindIf(NotificationWireAdmission::class, static fn (Application $app) => new class(
    $app->make('db')->connection('pgsql'), $app->make(PgAuditEpochFence::class),
) implements NotificationWireAdmission {
    public function __construct(private readonly ConnectionInterface $db, private readonly PgAuditEpochFence $fence) {}

    public function authorize(WireCall $call, ScopeContext $scope): AuthzSnapshot
    {
        $identity = $call->context;
        $snapshot = new AuthzSnapshot($identity->policyEpoch, $identity->roleRevision, $identity->accessEpoch, $identity->orgEpoch);
        try {
            TenantSqlTransaction::run($this->db, $scope, fn (ConnectionInterface $db) => $this->assertCurrent($db, $call, $snapshot));
        } catch (PolicyEpochDriftException) {
            throw new WireError('notification_session_denied', 403, 'The notification producer session is no longer current.');
        }

        return $snapshot;
    }

    public function assertCurrent(ConnectionInterface $transaction, WireCall $call, AuthzSnapshot $snapshot): void
    {
        $input = $call->payload();
        $session = AuditActiveSession::from($input->session_key ?? null, $input->channel ?? null);
        $this->fence->assertCurrent($transaction, $call->context, $session, $snapshot);
    }
});

require_once __DIR__.'/CommsFeaturesServiceProvider.php';

return [
    CompanyFeedServiceProvider::class,
    SocKitBindings::class,
    EventsAuditServiceProvider::class,
    ChatomServiceProvider::class,
    AttachmentsServiceProvider::class,
    PollServiceProvider::class,
    VoiceMessageServiceProvider::class,
    WebhooksServiceProvider::class,
    MessengerServiceProvider::class,
    EntityDiscussionsServiceProvider::class,
    ApplicationManagerServiceProvider::class,
    ReverbServiceProvider::class,
    NotificationsServiceProvider::class,
    \FlexCrm\Comms\CommsFeaturesServiceProvider::class,
];
