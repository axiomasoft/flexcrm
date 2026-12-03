<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

/**
 * Input DTO for `constructors.fields.define` (`constructors_define_custom_field`, 0 runtime DDL).
 */
final readonly class DefineCustomFieldInput
{
    public function __construct(
        public string $entityTypeKey,
        public string $fieldUid,
        public string $fieldSlug,
        public string $fieldType,
        public ?int $decimalScale = null,
        public ?string $dictionaryId = null,
        public ?string $formulaAstJson = null,
        public bool $isIndexed = false,
        public bool $isUnique = false,
        public bool $isRequired = false,
        public string $configJson = '{}',
        public string $optionsJson = '[]',
    ) {}

    /**
     * @param array<string, mixed>|null $formulaAst
     * @param array<string, mixed> $config
     * @param list<array{option_key: string, label: string, sort_order?: int}> $options
     */
    #[\NoDiscard]
    public static function fromSpec(
        string $entityTypeKey,
        string $fieldUid,
        string $fieldSlug,
        string $fieldType,
        ?int $decimalScale = null,
        ?string $dictionaryId = null,
        ?array $formulaAst = null,
        bool $isIndexed = false,
        bool $isUnique = false,
        bool $isRequired = false,
        array $config = [],
        array $options = [],
    ): self {
        return new self(
            entityTypeKey: $entityTypeKey,
            fieldUid: $fieldUid,
            fieldSlug: $fieldSlug,
            fieldType: $fieldType,
            decimalScale: $decimalScale,
            dictionaryId: $dictionaryId,
            formulaAstJson: $formulaAst !== null
                ? json_encode($formulaAst, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : null,
            isIndexed: $isIndexed,
            isUnique: $isUnique,
            isRequired: $isRequired,
            configJson: $config === []
                ? '{}'
                : json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            optionsJson: json_encode($options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }
}
