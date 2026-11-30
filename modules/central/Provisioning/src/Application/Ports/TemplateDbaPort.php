<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Ports;

interface TemplateDbaPort
{
    public function assertDbaSession(object $dbaConnection): void;

    public function resolveTemplateDbName(int $version, ?string $override): string;

    /** @return array<string, mixed>|null */
    public function physicalTemplate(object $dbaConnection, string $database): ?array;

    /**
     * @param  array<string, mixed>  $physical
     * @param  array<string, mixed>  $template
     */
    public function matchesPhysical(array $physical, array $template, int $version): bool;

    /**
     * @param  array{protocol: string, owner_id: string, resource_ref: string, incarnation: string, recovery_generation: string}  $marker
     * @param  list<array<string, mixed>>  $orderedMigrations
     * @param  array<string, mixed>  $options
     */
    public function buildStagingDatabase(
        object $dbaConnection,
        callable $dbConnector,
        string $templateId,
        int $version,
        string $targetDb,
        string $stagingDb,
        array $marker,
        array $orderedMigrations,
        array $options,
    ): string;

    public function dropDatabase(object $dbaConnection, string $database): void;

    public function promoteStagingToLive(object $dbaConnection, string $stagingDb, string $targetDb): void;

    /**
     * @param  array<string, string>  $expectedMarker
     * @param  array<string, mixed>  $options
     * @return array{verification: array<string, mixed>, schema_digest: string, schema_digest_binary: string}
     */
    public function verifyLiveTemplate(
        object $dbaConnection,
        callable $dbConnector,
        string $targetDb,
        string $expectedSchemaHash,
        array $expectedMarker,
        array $options,
    ): array;

    public function dropRetiredTemplate(object $dbaConnection, string $dbName): void;

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{key_id: string, secret_key_base64url: string}|null  $signingKey
     * @return array<string, mixed>
     */
    public function buildManifest(array $payload, ?array $signingKey): array;
}
