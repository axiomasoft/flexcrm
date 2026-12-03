<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure\Adapters;

use FlexCrm\Modules\Identity\Application\Ports\RevocationNotifierPort;
use FlexCrm\Modules\Identity\Infrastructure\IdentityDatabase;
use FlexCrm\Modules\Identity\Infrastructure\RedisRevocation;

final readonly class RedisRevocationNotifier implements RevocationNotifierPort
{
    public function __construct(
        private IdentityDatabase $database,
        private RedisRevocation $redis,
    ) {}

    public function scheduleAfterCommit(string $key, int $epoch): void
    {
        $this->redis->afterCommit($this->database->connection(), $key, $epoch);
    }

    public function syncEpoch(string $key, int $epoch): void
    {
        $this->redis->syncIdentityEpoch($key, $epoch);
    }
}
