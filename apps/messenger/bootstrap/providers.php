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
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\PolicyEpochDriftException;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexCrm\Messenger\MessengerFeaturesServiceProvider;
use FlexCrm\Messenger\MessengerTenantBoundaryServiceProvider;
use FlexChassis\Wire\Server\WireActiveSession;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\EntityDiscussionsServiceProvider;
use FlexCrm\Modules\Messenger\Infrastructure\Realtime\FlexCrmChannelNamer;
use FlexCrm\Modules\Messenger\MessengerServiceProvider;
use FlexCrm\Modules\Notifications\Application\Ports\ChannelVersions;
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use FlexCrm\Modules\Notifications\Infrastructure\NotificationsServiceProvider;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\NotificationWireAdmission;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Laravel\Reverb\ApplicationManagerServiceProvider;
use Laravel\Reverb\ReverbServiceProvider;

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

app()->bindIf(NotificationWireAdmission::class, static fn (Application $app) => new class(
    $app->make('db')->connection('pgsql'),
) implements NotificationWireAdmission {
    public function __construct(private readonly ConnectionInterface $db) {}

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
        $session = WireActiveSession::from($input->session_key ?? null, $input->channel ?? null, deniedErrorCode: 'notification_session_denied');
        if (!is_string($input->assignment_id ?? null) || !UuidV7::isValid($input->assignment_id)
            || !is_int($input->session_epoch ?? null) || $input->session_epoch < 1) {
            throw new WireError('notification_session_denied', 403, 'A current producer session is required.');
        }

        $pdo = $transaction->getRawPdo();
        $identity = $call->context;
        if ($transaction !== $this->db || $transaction->transactionLevel() !== 1 || !$pdo instanceof PDO
            || !$pdo->inTransaction() || $identity->roleRevision < 1 || $identity->roleRevision !== $snapshot->activeRoleVersion) {
            throw new PolicyEpochDriftException();
        }
        $query = $pdo->prepare('SELECT access.verify_notification_dispatch_v1(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        if (!$query || !$query->execute([
            $identity->accountId, $identity->scopeId, $identity->actorId, $identity->activeRoleId,
            $session->key, $session->channel, $input->assignment_id, $identity->roleRevision,
            $input->session_epoch, $snapshot->accessEpoch, $snapshot->orgEpoch, $snapshot->policyEpoch,
        ]) || $query->fetchColumn() !== true) {
            throw new PolicyEpochDriftException();
        }
    }
});

return [
    MessengerTenantBoundaryServiceProvider::class,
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
    MessengerFeaturesServiceProvider::class,
];
