<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Persistence;

use DateTimeImmutable;
use DateTimeInterface;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use Illuminate\Database\ConnectionInterface;

final readonly class PgInstalledAppRepository implements InstalledAppRepository
{
    public function __construct(
        private ConnectionInterface $db,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function findBySlug(string $accountId, string $slug): ?InstalledApp
    {
        $row = $this->db->selectOne(<<<'SQL'
            SELECT id, account_id, app_code, slug, delivery_tier, trust_tier,
                   tariff_slot, companion_external_slot, lifecycle_state,
                   installed_version, seed_checksum_sha256, service_principal_id,
                   offboard_archive_s3_uri, purge_eligible_after, manifest_snapshot,
                   installed_by, installed_at, updated_at
              FROM mod.installed_apps
             WHERE account_id = ? AND slug = ?
            SQL, [$accountId, $slug]);

        return $row !== null ? $this->hydrateRow((array) $row) : null;
    }

    #[\NoDiscard]
    public function findByAppCode(string $accountId, string $appCode): ?InstalledApp
    {
        $row = $this->db->selectOne(<<<'SQL'
            SELECT id, account_id, app_code, slug, delivery_tier, trust_tier,
                   tariff_slot, companion_external_slot, lifecycle_state,
                   installed_version, seed_checksum_sha256, service_principal_id,
                   offboard_archive_s3_uri, purge_eligible_after, manifest_snapshot,
                   installed_by, installed_at, updated_at
              FROM mod.installed_apps
             WHERE account_id = ? AND app_code = ?
            SQL, [$accountId, $appCode]);

        return $row !== null ? $this->hydrateRow((array) $row) : null;
    }

    #[\NoDiscard]
    public function listForAccount(string $accountId): array
    {
        $rows = $this->db->select(<<<'SQL'
            SELECT id, account_id, app_code, slug, delivery_tier, trust_tier,
                   tariff_slot, companion_external_slot, lifecycle_state,
                   installed_version, seed_checksum_sha256, service_principal_id,
                   offboard_archive_s3_uri, purge_eligible_after, manifest_snapshot,
                   installed_by, installed_at, updated_at
              FROM mod.installed_apps
             WHERE account_id = ?
             ORDER BY slug ASC
            SQL, [$accountId]);

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateRow((array) $row);
        }

        return $out;
    }

    public function save(InstalledApp $app): void
    {
        $manifestJson = $this->canonicalizer->canonicalizeValue($app->manifestSnapshot, true);

        $this->db->statement(<<<'SQL'
            INSERT INTO mod.installed_apps (
                id, account_id, app_code, slug, delivery_tier, trust_tier,
                tariff_slot, companion_external_slot, lifecycle_state,
                installed_version, seed_checksum_sha256, service_principal_id,
                offboard_archive_s3_uri, purge_eligible_after, manifest_snapshot,
                installed_by, installed_at, updated_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?,
                ?, ?, ?,
                ?, ?, ?::jsonb,
                ?, ?, ?
            )
            ON CONFLICT (account_id, slug) DO UPDATE SET
                lifecycle_state = EXCLUDED.lifecycle_state,
                installed_version = EXCLUDED.installed_version,
                seed_checksum_sha256 = EXCLUDED.seed_checksum_sha256,
                service_principal_id = EXCLUDED.service_principal_id,
                offboard_archive_s3_uri = EXCLUDED.offboard_archive_s3_uri,
                purge_eligible_after = EXCLUDED.purge_eligible_after,
                manifest_snapshot = EXCLUDED.manifest_snapshot,
                updated_at = EXCLUDED.updated_at
            SQL, [
            $app->id,
            $app->accountId,
            $app->appCode->value,
            $app->slug,
            $app->deliveryTier,
            $app->trustTier,
            $app->tariffSlot,
            $app->companionExternalSlot,
            $app->lifecycleState->value,
            $app->installedVersion,
            $app->seedChecksumSha256,
            $app->servicePrincipalId,
            $app->offboardArchiveS3Uri,
            $app->purgeEligibleAfter?->format(DateTimeInterface::ATOM),
            $manifestJson,
            $app->installedBy,
            $app->installedAt->format(DateTimeInterface::ATOM),
            $app->updatedAt->format(DateTimeInterface::ATOM),
        ]);
    }

    public function appendLifecycleEvent(AppLifecycleEvent $event): void
    {
        $detailsJson = $this->canonicalizer->canonicalizeValue($event->detailsJson, true);

        $this->db->statement(<<<'SQL'
            INSERT INTO mod.lifecycle_events (
                id, account_id, installed_app_id, from_state, to_state,
                operation_id, idempotency_key, actor_id, reason_code,
                details_json, occurred_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?)
            ON CONFLICT (account_id, idempotency_key) DO NOTHING
            SQL, [
            $event->id,
            $event->accountId,
            $event->installedAppId,
            $event->fromState->value,
            $event->toState->value,
            $event->operationId,
            $event->idempotencyKey,
            $event->actorId,
            $event->reasonCode,
            $detailsJson,
            $event->occurredAt->format(DateTimeInterface::ATOM),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateRow(array $row): InstalledApp
    {
        $rawSnapshot = $row['manifest_snapshot'] ?? '{}';
        /** @var mixed $decodedSnapshot */
        $decodedSnapshot = is_string($rawSnapshot)
            ? json_decode($rawSnapshot, true, 64, JSON_THROW_ON_ERROR)
            : $rawSnapshot;

        return new InstalledApp(
            id: (string) ($row['id'] ?? ''),
            accountId: (string) ($row['account_id'] ?? ''),
            appCode: AppCode::fromString((string) ($row['app_code'] ?? '')),
            slug: (string) ($row['slug'] ?? ''),
            deliveryTier: (string) ($row['delivery_tier'] ?? ''),
            trustTier: (string) ($row['trust_tier'] ?? ''),
            tariffSlot: (string) ($row['tariff_slot'] ?? ''),
            companionExternalSlot: isset($row['companion_external_slot']) && is_string($row['companion_external_slot'])
                ? $row['companion_external_slot']
                : null,
            lifecycleState: AppLifecycleState::from((string) ($row['lifecycle_state'] ?? 'available')),
            installedVersion: (string) ($row['installed_version'] ?? ''),
            seedChecksumSha256: trim((string) ($row['seed_checksum_sha256'] ?? '')),
            manifestSnapshot: is_array($decodedSnapshot) ? $decodedSnapshot : [],
            installedBy: (string) ($row['installed_by'] ?? ''),
            installedAt: new DateTimeImmutable((string) ($row['installed_at'] ?? 'now')),
            updatedAt: new DateTimeImmutable((string) ($row['updated_at'] ?? 'now')),
            servicePrincipalId: isset($row['service_principal_id']) && is_string($row['service_principal_id'])
                ? $row['service_principal_id']
                : null,
            offboardArchiveS3Uri: isset($row['offboard_archive_s3_uri']) && is_string($row['offboard_archive_s3_uri'])
                ? $row['offboard_archive_s3_uri']
                : null,
            purgeEligibleAfter: isset($row['purge_eligible_after']) && is_string($row['purge_eligible_after'])
                ? new DateTimeImmutable($row['purge_eligible_after'])
                : null,
        );
    }
}
