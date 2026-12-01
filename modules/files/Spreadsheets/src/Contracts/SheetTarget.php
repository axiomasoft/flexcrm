<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Contracts;

interface SheetTarget
{
    public function driveId(): string;

    public function tenantId(): string;

    public function actorId(): string;

    public function actorType(): string;

    public function nodeId(): string;
}
