<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Queries;

use FlexCrm\Sdk\Settings\SettingsScopeLevel;

final readonly class ResolveEffectiveSettingOutput
{
    public function __construct(
        public string $settingKey,
        public string $valueJson,
        public SettingsScopeLevel $effectiveLevel,
        public string $effectiveScopeRef,
        public bool $locked,
        public bool $isSecret,
        public bool $fromCache = false,
    ) {}

    #[\NoDiscard]
    public function value(): mixed
    {
        return json_decode($this->valueJson, true, 512, JSON_THROW_ON_ERROR);
    }
}
