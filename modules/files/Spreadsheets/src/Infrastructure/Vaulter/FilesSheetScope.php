<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetScope;
use LogicException;

final readonly class FilesSheetScope implements SheetScope
{
    public function __construct(public ScopeContext $context) {}

    public static function context(SheetScope $scope): ScopeContext
    {
        if (!$scope instanceof self) {
            throw new LogicException('Spreadsheets require a Files tenant scope.');
        }

        return $scope->context;
    }

    public function tenantId(): string
    {
        return $this->context->scopeId ?? throw new LogicException('Spreadsheets require an active company.');
    }

    public function accountId(): string
    {
        return $this->context->accountId;
    }

    public function actorId(): string
    {
        return $this->context->actorId ?? throw new LogicException('Spreadsheets require an active actor.');
    }

    public function activeRoleId(): ?string
    {
        return $this->context->activeRoleId;
    }

    public function isSystem(): bool
    {
        return $this->context->scopeMode->isSystem();
    }
}
