<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use FlexCrm\Modules\OfficeCollab\Infrastructure\Redis\RedisCollaborationControl;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Support\Facades\Log;
use Throwable;
use Vaulter\Collaboration\Revocation\ControlTransport;
use Vaulter\Database\VaulterDatabase;

final readonly class CollaborationControlTransport implements ControlTransport
{
    public function __construct(private Factory $redis, private VaulterDatabase $database) {}

    public function name(): string
    {
        return 'redis';
    }

    public function publish(string $message): void
    {
        $frame = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
        // Room lifecycle signals are emitted by Vaulter. Permission control is owned by Files.
        if (!in_array($frame['type'] ?? null, ['wakeup', 'handoff_request', 'epoch_bump_4409'], true)) {
            return;
        }
        $publish = function () use ($message): void {
            try {
                $this->redis->connection('collab_control')->publish(RedisCollaborationControl::CHANNEL, $message);
            } catch (Throwable $failure) {
                Log::warning('A collaboration room lifecycle signal was not published.', ['failure' => $failure::class]);
            }
        };
        $connection = $this->database->connection();
        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($publish);
            return;
        }

        $publish();
    }
}
