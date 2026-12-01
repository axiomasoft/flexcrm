<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Contracts;

interface SheetScope
{
    public function tenantId(): string;

    public function accountId(): string;

    public function actorId(): string;

    public function activeRoleId(): ?string;

    public function isSystem(): bool;
}
