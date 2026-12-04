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
        private ?Closure $clock = null,
    ) {}

    public function seedDefaults(string $accountId, string $installedVersion): array
    {
        $catalog = new ConstructionPermissionCatalog();
        $artifacts = [];

        foreach ($catalog->rolePresetGrants() as $preset) {
            $artifacts[] = [
                'artifact_kind' => 'role_preset',
                'artifact_key' => $preset->presetSlug,
                'payload' => [
                    'preset_slug' => $preset->presetSlug,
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
        if ($this->ks2Acts === null) {
            return [];
        }

        $now = $this->clock !== null
            ? ($this->clock)()
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $activeHolds = $this->ks2Acts->listActiveStatutoryHolds($accountId, $now);
        $blockers = [];

        foreach ($activeHolds as $act) {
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

        return $blockers;
    }
}
