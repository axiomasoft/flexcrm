<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports;

interface ChannelRepository
{
    /** @return array<string, mixed>|null */
    public function forMember(string $channelId, string $actorId): ?array;

    /** @return list<array<string, mixed>> */
    public function listForMember(string $actorId, ?string $after): array;

    public function register(string $channelId, ?string $companyId, string $visibility, string $kind, string $actorId): void;

    public function openCompanyDirect(string $companyId, string $channelId, string $actorId, string $recipientId): void;

    public function lock(string $channelId): void;

    public function freezeHoldingDirects(): int;
}
