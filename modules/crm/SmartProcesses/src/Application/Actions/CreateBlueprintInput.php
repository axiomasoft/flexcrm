<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

/**
 * Input DTO for `constructors.blueprints.create` (`constructors_create_task_template`).
 */
final readonly class CreateBlueprintInput
{
    public function __construct(
        public string $blueprintKind,
        public string $title,
        public string $specJson,
    ) {}

    /**
     * @param array<string, mixed> $spec
     */
    #[\NoDiscard]
    public static function fromSpec(
        string $blueprintKind,
        string $title,
        array $spec,
    ): self {
        return new self(
            blueprintKind: $blueprintKind,
            title: $title,
            specJson: json_encode($spec === [] ? (object) [] : $spec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }
}
