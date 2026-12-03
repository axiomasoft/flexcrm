<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

/**
 * Input DTO for `constructors.blueprints.instantiate` (`constructors_instantiate_task_template`).
 */
final readonly class InstantiateBlueprintInput
{
    public function __construct(
        public string $blueprintId,
        public string $anchorDateIso,
        public string $roleBindingsJson = '{}',
    ) {}

    /**
     * @param array<string, string> $roleBindings
     */
    #[\NoDiscard]
    public static function fromBindings(
        string $blueprintId,
        string $anchorDateIso,
        array $roleBindings = [],
    ): self {
        return new self(
            blueprintId: $blueprintId,
            anchorDateIso: $anchorDateIso,
            roleBindingsJson: $roleBindings === []
                ? '{}'
                : json_encode($roleBindings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }
}
