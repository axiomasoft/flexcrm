<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Ports;

interface RealtimeChannelResources
{
    /** @return array{entity_type: string, entity_id: string}|null */
    public function entity(string $company, string $channel, int $version): ?array;

    /** Returns null when the cursor no longer identifies a visible message. */
    public function delta(string $space, string $channel, ?string $after): ?array;

    public function member(string $type, string $resource): bool;
}
