<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Ports;

interface AnnouncementTargets
{
    /** @return array{acknowledged_at:string,newly_acknowledged:bool} */
    public function acknowledge(string $postId, string $actorId): array;

    /** @return array{published_at:string,scheduled_mask:int,operation_ids:list<string>} */
    public function reminderSchedule(string $postId, string $authorId): array;

    public function markScheduled(string $postId, int $count, string $authorId): void;

    /** @return list<string> */
    public function applyReminder(string $postId, int $count, int $limit): array;

    public function syncMembership(string $event, string $userId, string $companyId): void;

    /** @return array{post_id:string,total_targets:int,acknowledged_count:int,pending_count:int,exempt_count:int,pending_users:list<array<string,mixed>>,next_cursor:?string} */
    public function ackReport(string $postId, string $actorId, bool $canPublishCompany, ?string $afterUserId, int $limit): array;
}
