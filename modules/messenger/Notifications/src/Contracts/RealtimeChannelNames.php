<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Contracts;

interface RealtimeChannelNames
{
    public function versioned(string $account, string $space, string $id, int $version): string;

    public function accountChannel(string $account, string $type, string $id): string;

    /** @return array{account: string, type: string, id: string, version: ?int, presence: bool}|null */
    public function parse(string $name): ?array;
}
