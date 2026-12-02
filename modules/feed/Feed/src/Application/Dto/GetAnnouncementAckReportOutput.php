<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class GetAnnouncementAckReportOutput
{
    /**
     * @param list<AckRecipientStatusDto> $recipients
     */
    public function __construct(
        public string $postId,
        public int $totalTargets,
        public int $acknowledgedCount,
        public array $recipients = [],
        public ?string $nextCursor = null,
    ) {}
}
