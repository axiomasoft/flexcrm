<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Domain\Entities;

use FlexCrm\Sdk\Settings\SettingsScopeLevel;
use InvalidArgumentException;

final readonly class CascadeResolutionStep
{
    public function __construct(
        public SettingsScopeLevel $scopeLevel,
        public string $scopeRef,
        public ?string $deptPath,
        public bool $applied,
        public bool $locked,
        public bool $ignoredDueToParentLock,
        public mixed $rawOrMaskedValue,
    ) {
        if ($this->scopeRef === '') {
            throw new InvalidArgumentException('CascadeResolutionStep scopeRef must not be empty.');
        }
    }

    /**
     * @return array<string, string|int|bool|null>
     */
    #[\NoDiscard]
    public function toDtoMap(): array
    {
        return [
            'scope_level' => strtolower($this->scopeLevel->name),
            'scope_level_ord' => $this->scopeLevel->value,
            'scope_ref' => $this->scopeRef,
            'dept_path' => $this->deptPath,
            'applied' => $this->applied,
            'locked' => $this->locked,
            'ignored_due_to_parent_lock' => $this->ignoredDueToParentLock,
            'value_json' => json_encode(
                $this->rawOrMaskedValue,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ),
        ];
    }
}
