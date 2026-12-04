<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\VerticalHost\Application\Services\ThreeWaySeedSynchronizer;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SeededArtifactRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\SeededArtifact;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
require_once $repoRoot.'/packages/kernel/src/Identifiers/UuidV7.php';
require_once $repoRoot.'/packages/kernel/src/Json/JsonObject.php';
require_once $repoRoot.'/packages/kernel/src/Json/DuplicateJsonKeyException.php';
require_once $repoRoot.'/packages/kernel/src/Json/StreamingJsonLexer.php';
require_once $repoRoot.'/packages/kernel/src/Json/JcsCanonicalizer.php';
require_once $repoRoot.'/packages/kernel/src/Problem/ProblemCategory.php';
require_once $repoRoot.'/packages/kernel/src/Problem/FieldViolation.php';
require_once $repoRoot.'/packages/kernel/src/Problem/DomainProblem.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/Entities/SeededArtifact.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/Contracts/SeededArtifactRepository.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Application/Services/ThreeWaySeedSynchronizer.php';

final class ThreeWaySeedSynchronizerTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-0901-7000-8000-000000000001';
    private const string APP_ID = '0194f3a0-0901-7000-8000-000000000002';

    #[Test]
    public function upgradesUnchangedArtifactsAndPreservesUserCustomizations(): void
    {
        $repo = $this->inMemoryArtifactRepo($store);
        $materialized = [];
        $sync = new ThreeWaySeedSynchronizer(
            artifacts: $repo,
            artifactMaterializer: static function (string $kind, string $key, array $payload) use (&$materialized): void {
                $materialized[$kind.':'.$key] = $payload;
            },
        );

        $t0 = new DateTimeImmutable('2026-09-01T10:00:00Z', new DateTimeZone('UTC'));
        $initialReport = $sync->synchronizeOnInstall(
            accountId: self::ACCOUNT_ID,
            installedAppId: self::APP_ID,
            vendorVersion: '1.0.0',
            seedSpecs: [
                [
                    'artifact_kind' => 'saved_view',
                    'artifact_key' => 'active_sites_board',
                    'payload' => ['columns' => ['code', 'name'], 'sort' => 'code'],
                ],
                [
                    'artifact_kind' => 'typst_template',
                    'artifact_key' => 'summary_sheet',
                    'payload' => ['template_rev' => 1, 'paper' => 'A4'],
                ],
            ],
            now: $t0,
        );

        self::assertCount(2, $initialReport['created_keys']);

        // Simulate user customization on `saved_view:active_sites_board` (`current_payload_sha256 <> vendor_payload_sha256`)
        $existingView = $store['saved_view:active_sites_board'];
        $userCustomSha = $sync->computePayloadSha256(['columns' => ['code', 'name', 'custom_tag'], 'sort' => 'name']);
        $customizedArtifact = new SeededArtifact(
            id: $existingView->id,
            accountId: $existingView->accountId,
            installedAppId: $existingView->installedAppId,
            artifactKind: $existingView->artifactKind,
            artifactKey: $existingView->artifactKey,
            targetEntityRef: $existingView->targetEntityRef,
            vendorVersion: $existingView->vendorVersion,
            vendorPayloadSha256: $existingView->vendorPayloadSha256,
            currentPayloadSha256: $userCustomSha,
            syncedAt: $t0,
        );
        self::assertTrue($customizedArtifact->isUserCustomized);
        $repo->upsert($customizedArtifact);
        $materialized['saved_view:active_sites_board'] = ['columns' => ['code', 'name', 'custom_tag'], 'sort' => 'name'];

        $t1 = new DateTimeImmutable('2026-09-15T10:00:00Z', new DateTimeZone('UTC'));
        $upgradeReport = $sync->synchronizeOnUpgrade(
            accountId: self::ACCOUNT_ID,
            installedAppId: self::APP_ID,
            toVendorVersion: '1.1.0',
            upgradeSpecs: [
                [
                    'artifact_kind' => 'saved_view',
                    'artifact_key' => 'active_sites_board',
                    'payload' => ['columns' => ['code', 'name', 'status'], 'sort' => 'code'],
                ],
                [
                    'artifact_kind' => 'typst_template',
                    'artifact_key' => 'summary_sheet',
                    'payload' => ['template_rev' => 2, 'paper' => 'A4'],
                ],
            ],
            permissionRiskClasses: [],
            now: $t1,
        );

        self::assertSame(['typst_template:summary_sheet'], $upgradeReport['upgraded_keys']);
        self::assertSame(['saved_view:active_sites_board'], $upgradeReport['preserved_customized_keys']);

        // Unchanged by user -> upgraded to v1.1.0
        self::assertSame('1.1.0', $store['typst_template:summary_sheet']->vendorVersion);
        self::assertFalse($store['typst_template:summary_sheet']->isUserCustomized);
        self::assertSame(2, $materialized['typst_template:summary_sheet']['template_rev']);

        // Customized by user -> preserved untouched!
        self::assertTrue($store['saved_view:active_sites_board']->isUserCustomized);
        self::assertSame($userCustomSha, $store['saved_view:active_sites_board']->currentPayloadSha256);
        self::assertSame(['code', 'name', 'custom_tag'], $materialized['saved_view:active_sites_board']['columns']);
    }

    #[Test]
    public function neverSilentlyAddsCriticalPermissionToExistingRole(): void
    {
        $repo = $this->inMemoryArtifactRepo($store);
        $appliedPayloads = [];
        $sync = new ThreeWaySeedSynchronizer(
            artifacts: $repo,
            artifactMaterializer: static function (string $kind, string $key, array $payload) use (&$appliedPayloads): void {
                $appliedPayloads[$kind.':'.$key] = $payload;
            },
        );

        $t0 = new DateTimeImmutable('2026-09-01T10:00:00Z', new DateTimeZone('UTC'));
        $_initial = $sync->synchronizeOnInstall(
            accountId: self::ACCOUNT_ID,
            installedAppId: self::APP_ID,
            vendorVersion: '1.0.0',
            seedSpecs: [
                [
                    'artifact_kind' => 'role_preset',
                    'artifact_key' => 'hospitality.front_desk',
                    'payload' => [
                        'key' => 'hospitality.front_desk',
                        'seat_kind' => 'internal_crm_user',
                        'grants' => ['hospitality.reservation.read', 'hospitality.reservation.create'],
                    ],
                ],
            ],
            now: $t0,
        );

        $t1 = new DateTimeImmutable('2026-09-20T10:00:00Z', new DateTimeZone('UTC'));
        $upgrade = $sync->synchronizeOnUpgrade(
            accountId: self::ACCOUNT_ID,
            installedAppId: self::APP_ID,
            toVendorVersion: '1.2.0',
            upgradeSpecs: [
                [
                    'artifact_kind' => 'role_preset',
                    'artifact_key' => 'hospitality.front_desk',
                    'previous_grants' => ['hospitality.reservation.read', 'hospitality.reservation.create'],
                    'payload' => [
                        'key' => 'hospitality.front_desk',
                        'seat_kind' => 'internal_crm_user',
                        'grants' => [
                            'hospitality.reservation.read',
                            'hospitality.reservation.create',
                            'hospitality.guest_note.read',
                            'hospitality.folio.force_purge_ledger',
                        ],
                    ],
                ],
            ],
            permissionRiskClasses: [
                'hospitality.reservation.read' => 'standard',
                'hospitality.reservation.create' => 'standard',
                'hospitality.guest_note.read' => 'standard',
                'hospitality.folio.force_purge_ledger' => 'critical',
            ],
            now: $t1,
        );

        self::assertSame(
            ['hospitality.front_desk' => ['hospitality.folio.force_purge_ledger']],
            $upgrade['skipped_critical_permissions'],
        );
        self::assertSame(
            ['hospitality.reservation.read', 'hospitality.reservation.create', 'hospitality.guest_note.read'],
            $upgrade['effective_role_grants']['hospitality.front_desk'],
        );
        self::assertNotContains(
            'hospitality.folio.force_purge_ledger',
            $appliedPayloads['role_preset:hospitality.front_desk']['grants'],
        );
    }

    /**
     * @param array<string, SeededArtifact>|null $store
     */
    private function inMemoryArtifactRepo(?array &$store = null): SeededArtifactRepository
    {
        $store = [];

        return new class($store) implements SeededArtifactRepository
        {
            /**
             * @param array<string, SeededArtifact> $items
             */
            public function __construct(private array &$items) {}

            public function listByInstalledApp(string $accountId, string $installedAppId): array
            {
                $out = [];
                foreach ($this->items as $k => $item) {
                    if ($item->accountId === $accountId && $item->installedAppId === $installedAppId) {
                        $out[$k] = $item;
                    }
                }

                return $out;
            }

            public function upsert(SeededArtifact $artifact): void
            {
                $this->items[$artifact->artifactKind.':'.$artifact->artifactKey] = $artifact;
            }
        };
    }
}
