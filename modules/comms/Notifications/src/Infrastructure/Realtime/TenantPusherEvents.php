<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Realtime;

use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use FlexCrm\Modules\Notifications\Domain\RealtimeUserKey;
use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Protocols\Pusher\EventHandler;

final class TenantPusherEvents extends EventHandler
{
    public function __construct(
        private readonly SignedInConnections $connections,
        private readonly RealtimeSessions $sessions,
        private readonly RealtimeChannelNames $names,
    ) {
        parent::__construct($connections);
    }

    public function handle(Connection $connection, string $event, array $payload = []): void
    {
        if ($event === 'pusher:signin') {
            $this->signIn($connection, $payload);

            return;
        }

        parent::handle($connection, $event, $payload);
    }

    public function subscribe(Connection $connection, string $channel, ?string $auth = null, ?string $data = null): void
    {
        $identity = $this->connections->identity($connection);
        $requested = $this->names->parse($channel);
        $user = $identity === null ? null : RealtimeUserKey::parse($identity['key']);
        if ($identity === null || $user === null || $requested === null || $requested['account'] !== $user[0]
            || ($requested['type'] === 'user' && $requested['id'] !== $user[1])
            || ($requested['presence'] && (json_decode($data ?? '', true)['user_id'] ?? null) !== $user[1])
            || !$this->sessions->matches($connection->id(), $identity['key'], $identity['epoch'])) {
            $this->deny($connection, 'realtime_subscription_denied', $channel);

            return;
        }

        parent::subscribe($connection, $channel, $auth, $data);
    }

    private function signIn(Connection $connection, array $payload): void
    {
        $userData = $payload['user_data'] ?? null;
        $auth = $payload['auth'] ?? null;
        $app = $connection->app();
        if (!is_string($userData) || strlen($userData) > 1024 || !is_string($auth) || $app->secret() === '') {
            $this->deny($connection, 'realtime_user_signin_required');

            return;
        }
        $expected = $app->key().':'.hash_hmac('sha256', $connection->id().'::user::'.$userData, $app->secret());
        $claims = json_decode($userData, true);
        $key = $claims['id'] ?? null;
        $epoch = $claims['session_epoch'] ?? null;
        $expiry = $claims['expires_at'] ?? null;
        $now = time();
        if (!hash_equals($expected, $auth) || !is_string($key) || RealtimeUserKey::parse($key) === null
            || !is_int($expiry) || $expiry < $now || $expiry > $now + 30 || !is_int($epoch) || $epoch < 0
            || !$this->connections->signIn($connection, $key, $epoch)) {
            $this->deny($connection, 'realtime_user_signin_required');

            return;
        }

        $this->send($connection, 'signin_success', ['user_data' => $userData]);
    }

    private function deny(Connection $connection, string $error, ?string $channel = null): void
    {
        $this->send($connection, $channel === null ? 'error' : 'subscription_error',
            ['status' => 403, 'code' => 403, 'message' => $error], $channel);
    }
}
