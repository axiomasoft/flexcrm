<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Sdk;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Verticals\PurgeBlocker;
use FlexCrm\Sdk\Verticals\VerticalLifecycleHook;
use FlexCrm\Verticals\Construction\Domain\Contracts\Ks2ActRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\Ks3CertificateRepository;

/**
 * Zero-DDL lifecycle hook providing deterministic 3-way SHA-256 seed artifacts
 * and 402-FZ Art. 29 statutory purge blockers (`S12`).
 */
final readonly class ConstructionLifecycleHook implements VerticalLifecycleHook
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private ?Ks2ActRepository $ks2Acts = null,
        private ?Ks3CertificateRepository $ks3Certificates = null,
        private ?Closure $clock = null,
    ) {}

    public function seedDefaults(string $accountId, string $installedVersion): array
    {
        $catalog = new ConstructionPermissionCatalog();
        $presetMeta = $catalog->presetMetadata();
        $artifacts = [];

        foreach ($catalog->rolePresetGrants() as $preset) {
            $meta = $presetMeta[$preset->presetSlug] ?? [];
            $presetKey = is_string($meta['preset_key'] ?? null) ? $meta['preset_key'] : $preset->presetSlug;
            $artifacts[] = [
                'artifact_kind' => 'role_preset',
                'artifact_key' => $presetKey,
                'payload' => [
                    'preset_slug' => $preset->presetSlug,
                    'preset_key' => $presetKey,
                    'grants' => $preset->permissionKeys,
                    'version' => $installedVersion,
                ],
                'target_entity_ref' => null,
            ];
        }

        $artifacts[] = [
            'artifact_kind' => 'typst_template',
            'artifact_key' => 'construction_ks2_act',
            'payload' => [
                'template_code' => 'ks2_act',
                'path' => 'modules/verticals/Construction/templates/ks2_act.typ',
                'version' => $installedVersion,
            ],
            'target_entity_ref' => null,
        ];

        $artifacts[] = [
            'artifact_kind' => 'typst_template',
            'artifact_key' => 'construction_ks3_certificate',
            'payload' => [
                'template_code' => 'ks3_certificate',
                'path' => 'modules/verticals/Construction/templates/ks3_certificate.typ',
                'version' => $installedVersion,
            ],
            'target_entity_ref' => null,
        ];

        $settings = [];
        foreach ((new ConstructionSettingsContributor())->settings() as $def) {
            $settings[$def->key] = $def->defaultValue;
        }
        $artifacts[] = [
            'artifact_kind' => 'settings_defaults',
            'artifact_key' => 'construction_defaults',
            'payload' => [
                'defaults' => $settings,
                'version' => $installedVersion,
            ],
            'target_entity_ref' => null,
        ];

        return $artifacts;
    }

    public function upgradeSeeded(string $accountId, string $fromVersion, string $toVersion): array
    {
        return $this->seedDefaults($accountId, $toVersion);
    }

    public function inspectPurgeBlockers(string $accountId): array
    {
        $now = $this->clock !== null
            ? ($this->clock)()
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));

        if ($this->ks2Acts === null || $this->ks3Certificates === null) {
            return [
                new PurgeBlocker(
                    blockerCode: 'construction.statutory_hold_repository_unwired',
                    reason: 'Cannot verify 402-FZ Art. 29 statutory retention holds because KS-2/KS-3 custody repositories are not wired; failing closed.',
                    retainUntil: $now->modify('+5 years'),
                ),
            ];
        }

        $blockers = [];

        foreach ($this->ks2Acts->listActiveStatutoryHolds($accountId, $now) as $act) {
            if ($act->statutoryHoldUntil === null || $act->statutoryHoldUntil <= $now) {
                continue;
            }

            $blockers[] = new PurgeBlocker(
                blockerCode: 'construction.ks2_statutory_hold_active',
                reason: sprintf(
                    'KS-2 act "%s" is under 402-FZ Art. 29 statutory retention until %s.',
                    $act->actNumber,
                    $act->statutoryHoldUntil->format(DateTimeImmutable::ATOM),
                ),
                retainUntil: $act->statutoryHoldUntil,
                blockingEntityRef: EntityRef::of('construction.ks2_act', $act->id),
            );
        }

        foreach ($this->ks3Certificates->listActiveStatutoryHolds($accountId, $now) as $cert) {
            if ($cert->statutoryHoldUntil === null || $cert->statutoryHoldUntil <= $now) {
                continue;
            }

            $blockers[] = new PurgeBlocker(
                blockerCode: 'construction.ks3_statutory_hold_active',
                reason: sprintf(
                    'KS-3 certificate "%s" is under 402-FZ Art. 29 statutory retention until %s.',
                    $cert->certificateNumber,
                    $cert->statutoryHoldUntil->format(DateTimeImmutable::ATOM),
                ),
                retainUntil: $cert->statutoryHoldUntil,
                blockingEntityRef: EntityRef::of('construction.ks3_certificate', $cert->id),
            );
        }

        return $blockers;
    }
}
