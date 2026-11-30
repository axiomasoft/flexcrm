<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Ports;

interface TemplateCatalogRepositoryPort
{
    public function assertOutsideTransaction(object $controlConnection, object $dbaConnection): void;

    public function assertSameCluster(object $controlConnection, object $dbaConnection): void;

    /** @return array<string, mixed>|null */
    public function loadTemplate(object $controlConnection, int $version, bool $lock = false): ?array;

    /** @return array<string, mixed> */
    public function insertBuildingTemplate(
        object $controlConnection,
        string $templateId,
        int $version,
        string $targetDb,
        string $schemaHash,
    ): array;

    /** @param array<string, mixed> $template */
    public function registerReadyTemplate(
        object $controlConnection,
        object $dbaConnection,
        array $template,
        int $version,
    ): void;

    /**
     * Atomically transitions a retired template past retention with zero active sagas to `dropping`.
     *
     * @return array{action: 'skip'|'already_dropped'|'drop', template?: array<string, mixed>, db_name?: string}
     */
    public function beginTemplateRetirement(object $controlConnection, int $version): array;

    public function markTemplateDropped(object $controlConnection, string $templateId): void;
}
