<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime;

use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;

final readonly class SheetsCallTarget implements SheetTarget
{
    public function __construct(
        public string $drive,
        public string $tenant,
        public string $actor,
        public string $type,
        public string $node,
    ) {}

    public function driveId(): string
    {
        return $this->drive;
    }

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function actorId(): string
    {
        return $this->actor;
    }

    public function actorType(): string
    {
        return $this->type;
    }

    public function nodeId(): string
    {
        return $this->node;
    }
}
