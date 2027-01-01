<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Queries;

use FlexCrm\Modules\Settings\Domain\Entities\CascadeResolutionStep;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;

final readonly class ExplainSettingsCascadeOutput
{
    /**
     * @param list<array<string, string|int|bool|null>> $steps
     */
    public function __construct(
        public string $settingKey,
        public string $effectiveValueJson,
        public SettingsScopeLevel $effectiveLevel,
        public string $effectiveScopeRef,
        public bool $locked,
        public ?SettingsScopeLevel $lockedByLevel,
        public bool $isSecret,
        public array $steps,
    ) {}

    /**
     * @param list<CascadeResolutionStep> $resolutionSteps
     */
    #[\NoDiscard]
    public static function fromSteps(
        string $settingKey,
        mixed $effectiveValue,
        SettingsScopeLevel $effectiveLevel,
        string $effectiveScopeRef,
        bool $locked,
        ?SettingsScopeLevel $lockedByLevel,
        bool $isSecret,
        array $resolutionSteps,
    ): self {
        return new self(
            settingKey: $settingKey,
            effectiveValueJson: json_encode(
                $effectiveValue,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ),
            effectiveLevel: $effectiveLevel,
            effectiveScopeRef: $effectiveScopeRef,
            locked: $locked,
            lockedByLevel: $lockedByLevel,
            isSecret: $isSecret,
            steps: array_map(
                static fn (CascadeResolutionStep $step): array => $step->toDtoMap(),
                $resolutionSteps,
            ),
        );
    }

    #[\NoDiscard]
    public function effectiveValue(): mixed
    {
        return json_decode($this->effectiveValueJson, true, 512, JSON_THROW_ON_ERROR);
    }
}
