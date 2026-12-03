<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

/**
 * Input DTO for `smart_process.schema.evolve` (`sp_evolve_schema`, 0 runtime DDL, dryRun supported).
 *
 * `stagesJson` and `flsPoliciesJson` are JSON arrays encoded as text to preserve
 * strict `additionalProperties: false` boundary schemas.
 */
final readonly class EvolveSmartProcessSchemaInput
{
    public function __construct(
        public string $typeSlug,
        public string $title,
        public string $titlePlural = '',
        public bool $dryRun = false,
        public string $stagesJson = '[]',
        public string $flsPoliciesJson = '[]',
        public ?string $defaultPipelineTitle = null,
    ) {}

    /**
     * @param list<array<string, mixed>> $stages
     * @param list<array<string, mixed>> $flsPolicies
     */
    #[\NoDiscard]
    public static function fromSchema(
        string $typeSlug,
        string $title,
        string $titlePlural = '',
        bool $dryRun = false,
        array $stages = [],
        array $flsPolicies = [],
        ?string $defaultPipelineTitle = null,
    ): self {
        return new self(
            typeSlug: $typeSlug,
            title: $title,
            titlePlural: $titlePlural !== '' ? $titlePlural : $title,
            dryRun: $dryRun,
            stagesJson: json_encode($stages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            flsPoliciesJson: json_encode($flsPolicies, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            defaultPipelineTitle: $defaultPipelineTitle,
        );
    }
}
