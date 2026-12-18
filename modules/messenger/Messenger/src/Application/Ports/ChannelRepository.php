<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports;

interface ChannelRepository
{
    /** @return array<string, mixed>|null */
    public function forMember(string $channelId, string $actorId): ?array;

    /** @return list<array<string, mixed>> */
    public function listForMember(string $actorId, ?string $after): array;

    /** @return list<array<string, mixed>> Candidates for an owner-checked channel list only. */
    public function candidatesForMember(string $actorId, ?string $after): array;

    /** @return array<string, mixed>|null */
    public function candidate(string $channelId, string $actorId, bool $lock = false): ?array;

    public function lockProject(string $company, string $project): ?string;

    public function bindProject(string $company, string $project, string $channel, string $actor): void;

    /** @param list<string> $roster */
    public function confirmProject(string $company, string $project, string $channel, array $roster): void;

    public function projectEpoch(string $project, string $channel): ?int;

    public function advanceProjectFence(string $company, string $project, string $channel, int $nextEpoch, bool $archive): void;

    public function register(string $channelId, ?string $companyId, string $visibility, string $kind, string $actorId): void;

    public function openCompanyDirect(string $companyId, string $channelId, string $actorId, string $recipientId): void;

    public function lock(string $channelId): void;

    public function freezeHoldingDirects(): int;
}
