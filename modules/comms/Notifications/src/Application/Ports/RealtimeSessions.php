<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Ports;

interface RealtimeSessions
{
    public function epoch(string $userKey): int;

    public function bind(string $socket, string $userKey, int $epoch): bool;

    public function matches(string $socket, string $userKey, int $epoch): bool;

    public function forget(string $socket): void;

    /** @return list<string> */
    public function revoke(string $account, string $actor, string $event): array;
}
