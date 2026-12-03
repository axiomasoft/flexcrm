<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts;

use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\Data\ResolvedSetting;

interface OrgSettingsCascadeInterface
{
    public function setSetting(
        OrgActorContext $context,
        string $scopeLevel,
        string $settingKey,
        mixed $value,
        ?string $companyId = null,
        ?string $userId = null,
        bool $isSensitive = false,
    ): void;

    public function resolve(
        string $accountId,
        string $settingKey,
        ?string $companyId = null,
        ?string $userId = null,
    ): ?ResolvedSetting;

    public function resolveLocale(string $accountId, ?string $companyId = null, ?string $userId = null): string;
}
