<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Domain\Entities;

use FlexCrm\Sdk\Settings\SettingsScopeLevel;

/** Only the trusted decryption path may receive the original secret override. */
final readonly class CascadeResolution
{
    public bool $locked;

    /** @param list<CascadeResolutionStep> $steps */
    public function __construct(
        public mixed $value,
        public SettingsScopeLevel $effectiveLevel,
        public string $effectiveScopeRef,
        public ?SettingsScopeLevel $lockedByLevel,
        public array $steps,
        public ?SettingOverride $winningOverride,
    ) {
        $this->locked = $lockedByLevel !== null;
    }
}
