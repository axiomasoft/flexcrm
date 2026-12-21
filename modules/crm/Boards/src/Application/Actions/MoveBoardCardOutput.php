<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

final readonly class MoveBoardCardOutput
{
    public function __construct(
        public string $boardId,
        public string $entityType,
        public string $entityId,
        public string $columnId,
        public string $rankKey,
        public bool $wipSoftWarning,
        public bool $rebalanceScheduled,
        public int $automationsTriggered,
        public int $notificationsEmitted,
        public ?string $positionVersion = null,
    ) {}
}
