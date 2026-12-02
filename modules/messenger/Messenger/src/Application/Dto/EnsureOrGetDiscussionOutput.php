<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class EnsureOrGetDiscussionOutput
{
    public function __construct(
        public string $channelId,
        public int $aclVersion,
        public string $status,
        public bool $created,
    ) {}
}
