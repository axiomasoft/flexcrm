<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Infrastructure\Sdk;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Verticals\PurgeBlocker;
use FlexCrm\Sdk\Verticals\VerticalLifecycleHook;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\FolioRepository;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\ReservationRepository;

/**
 * Zero-DDL lifecycle hook for Hospitality PMS (`S12`, 152-FZ vs 402-FZ `pseudonymize_pii_keep_ledger`).
 */
final readonly class HospitalityLifecycleHook implements VerticalLifecycleHook
{
    public const int STATUTORY_RETENTION_DAYS = 1825;

    public const string ANONYMIZED_GUEST_CONTACT_UUID = '00000000-0000-7000-8000-000000000000';

    /**
     * @param ?Closure(string): list<PurgeBlocker> $blockerInspector
     */
    public function __construct(
        private ?ReservationRepository $reservations = null,
        private ?FolioRepository $folios = null,
        private ?Closure $blockerInspector = null,
    ) {}

    /**
     * @return list<array{
     *   artifact_kind: string,
     *   artifact_key: string,
     *   payload: array<string, mixed>,
     *   target_entity_ref?: string|null
     * }>
     */
    #[\NoDiscard]
    public function seedDefaults(string $accountId, string $installedVersion): array
    {
        return [
            [
                'artifact_kind' => 'role_preset',
                'artifact_key' => 'hospitality.front_desk',
                'payload' => [
                    'key' => 'hospitality.front_desk',
                    'seat_kind' => 'internal_crm_user',
                    'grants' => [
                        'hospitality.availability.read',
                        'hospitality.bookings.read',
                        'hospitality.bookings.write',
                        'hospitality.rooms.read',
                        'hospitality.rooms.manage',
                        'hospitality.folios.read',
                        'hospitality.folios.write',
                        'hospitality.folios.checkout',
                        'hospitality.rates.read',
                    ],
                ],
            ],
            [
                'artifact_kind' => 'role_preset',
                'artifact_key' => 'hospitality.revenue_manager',
                'payload' => [
                    'key' => 'hospitality.revenue_manager',
                    'seat_kind' => 'internal_crm_user',
                    'grants' => [
                        'hospitality.availability.read',
                        'hospitality.bookings.read',
                        'hospitality.rooms.read',
                        'hospitality.folios.read',
                        'hospitality.rates.read',
                        'hospitality.rates.manage',
                    ],
                ],
            ],
            [
                'artifact_kind' => 'role_preset',
                'artifact_key' => 'hospitality.general_manager',
                'payload' => [
                    'key' => 'hospitality.general_manager',
                    'seat_kind' => 'internal_crm_user',
                    'grants' => [
                        'hospitality.availability.read',
                        'hospitality.bookings.read',
                        'hospitality.bookings.write',
                        'hospitality.rooms.read',
                        'hospitality.rooms.manage',
                        'hospitality.folios.read',
                        'hospitality.folios.write',
                        'hospitality.folios.checkout',
                        'hospitality.rates.read',
                        'hospitality.rates.manage',
                    ],
                ],
            ],
            [
                'artifact_kind' => 'settings_defaults',
                'artifact_key' => 'hospitality.pms_defaults',
                'payload' => [
                    'version' => $installedVersion,
                    'default_currency' => 'RUB',
                    'default_checkin_time' => '14:00:00',
                    'default_checkout_time' => '12:00:00',
                    'erasure_strategy' => 'pseudonymize_pii_keep_ledger',
                    'statutory_retention_days' => self::STATUTORY_RETENTION_DAYS,
                ],
            ],
        ];
    }

    /**
     * @return list<array{
     *   artifact_kind: string,
     *   artifact_key: string,
     *   payload: array<string, mixed>,
     *   target_entity_ref?: string|null
     * }>
     */
    #[\NoDiscard]
    public function upgradeSeeded(string $accountId, string $fromVersion, string $toVersion): array
    {
        return $this->seedDefaults($accountId, $toVersion);
    }

    /**
     * @return list<PurgeBlocker>
     */
    #[\NoDiscard]
    public function inspectPurgeBlockers(string $accountId): array
    {
        if ($this->blockerInspector !== null) {
            return ($this->blockerInspector)($accountId);
        }

        if ($this->folios === null) {
            return [];
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $cutoff = $now->modify(sprintf('-%d days', self::STATUTORY_RETENTION_DAYS));
        $blockers = [];

        foreach ($this->folios->listWithinRetentionWindow($accountId, $cutoff) as $folio) {
            $retainUntil = $folio->createdAt->modify(sprintf('+%d days', self::STATUTORY_RETENTION_DAYS));
            $blockers[] = new PurgeBlocker(
                blockerCode: 'hospitality.folio_402fz_retention',
                reason: sprintf('Folio "%s" is under 402-FZ 1825-day statutory ledger retention.', $folio->folioNumber),
                retainUntil: $retainUntil,
                blockingEntityRef: EntityRef::of('hospitality.folio', $folio->id),
            );
        }

        return $blockers;
    }

    /**
     * Executes 152-FZ PII erasure via `pseudonymize_pii_keep_ledger`: replaces guest PII contact
     * references while preserving closed folio accounting ledger lines under 402-FZ (1825 days).
     *
     * @return array{erasure_strategy: string, statutory_retention_days: int, pseudonymized_reservations: int, preserved_folios: int}
     */
    #[\NoDiscard]
    public function handle152FzErasureRequest(
        string $accountId,
        string $companyId,
        string $guestContactId,
    ): array {
        // Count preserved folios before overwriting reservation.guest_contact_id with ANONYMIZED_GUEST_CONTACT_UUID.
        $preservedFolios = $this->folios?->countByGuestContact($accountId, $companyId, $guestContactId) ?? 0;

        $pseudonymized = $this->reservations?->pseudonymizeGuestContact(
            $accountId,
            $companyId,
            $guestContactId,
            self::ANONYMIZED_GUEST_CONTACT_UUID,
        ) ?? 0;

        return [
            'erasure_strategy' => 'pseudonymize_pii_keep_ledger',
            'statutory_retention_days' => self::STATUTORY_RETENTION_DAYS,
            'pseudonymized_reservations' => $pseudonymized,
            'preserved_folios' => $preservedFolios,
        ];
    }
}
