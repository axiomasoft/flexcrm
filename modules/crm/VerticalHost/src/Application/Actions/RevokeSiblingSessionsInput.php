<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

final readonly class RevokeSiblingSessionsInput
{
    public function __construct(
        public string $appSlug,
        public string $subjectUserId,
        public string $reasonCode,
        public int $minValidAppSeatEpoch,
        public int $minValidRoleEpoch,
        public int $revEpoch = 1,
    ) {}
}
