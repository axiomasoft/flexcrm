<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Realtime;

use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Protocols\Pusher\Channels\ChannelConnection;
use Laravel\Reverb\Protocols\Pusher\Managers\ArrayChannelManager;
use React\EventLoop\Loop;
use Throwable;
use WeakMap;
use WeakReference;

final class SignedInConnections extends ArrayChannelManager
{
    /** @var WeakMap<Connection, array{key: string, epoch: int}> */
    private WeakMap $identities;

    public function __construct(private readonly RealtimeSessions $sessions)
    {
        $this->identities = new WeakMap();
    }

    public function signIn(Connection $socket, string $key, int $epoch): bool
    {
        if (isset($this->identities[$socket]) || !$this->sessions->bind($socket->id(), $key, $epoch)) {
            return false;
        }
        $this->identities[$socket] = ['key' => $key, 'epoch' => $epoch];
        $reference = WeakReference::create($socket);
        Loop::addTimer(3600, static fn () => $reference->get()?->disconnect());

        return true;
    }

    /** @return array{key: string, epoch: int}|null */
    public function identity(Connection $socket): ?array
    {
        return $this->identities[$socket] ?? null;
    }

    public function connections(?string $channel = null): array
    {
        $connections = parent::connections($channel);
        if ($channel !== null) {
            return $connections;
        }

        // Reverb's termination controller and cluster handler both look up data('user_id') here.
        foreach ($this->identities as $socket => $identity) {
            if ($socket->app()->id() === $this->app()?->id()) {
                $connections[$socket->identifier()] = new ChannelConnection($socket, ['user_id' => $identity['key']]);
            }
        }

        return $connections;
    }

    public function unsubscribeFromAll(Connection $connection): void
    {
        parent::unsubscribeFromAll($connection);
        if (!isset($this->identities[$connection])) {
            return;
        }
        unset($this->identities[$connection]);
        try {
            $this->sessions->forget($connection->id());
        } catch (Throwable $error) {
            report($error);
        }
    }
}
