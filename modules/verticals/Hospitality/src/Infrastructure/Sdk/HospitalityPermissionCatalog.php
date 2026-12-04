<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Infrastructure\Sdk;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Access\RolePresetGrant;

/**
 * Declares Hospitality PMS permissions (`hospitality.{availability,bookings,rooms,folios,rates}.*`)
 * and role presets (`front_desk`, `revenue_manager`, `general_manager`), all bound to `app:hospitality`.
 */
final readonly class HospitalityPermissionCatalog implements PermissionCatalogContributor
{
    public const string APP_SLOT = 'app:hospitality';

    /**
     * @return list<PermissionDefinition>
     */
    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'hospitality.availability.read',
                domain: 'hospitality',
                title: 'Read room availability',
                description: 'Allows checking room availability and viewing the PMS chessboard.',
                supportedScopes: ['company'],
                requiredAppSlot: self::APP_SLOT,
            ),
            new PermissionDefinition(
                key: 'hospitality.bookings.read',
                domain: 'hospitality',
                title: 'Read reservations',
                description: 'Allows viewing reservation details and guest contact references.',
                supportedScopes: ['company', 'own'],
                requiredAppSlot: self::APP_SLOT,
            ),
            new PermissionDefinition(
                key: 'hospitality.bookings.write',
                domain: 'hospitality',
                title: 'Manage reservations',
                description: 'Allows creating bookings, assigning rooms, and performing check-in.',
                supportedScopes: ['company', 'own'],
                requiredAppSlot: self::APP_SLOT,
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'hospitality.rooms.read',
                domain: 'hospitality',
                title: 'Read properties and rooms',
                description: 'Allows viewing hotel properties, room types, and housekeeping statuses.',
                supportedScopes: ['company'],
                requiredAppSlot: self::APP_SLOT,
            ),
            new PermissionDefinition(
                key: 'hospitality.rooms.manage',
                domain: 'hospitality',
                title: 'Manage rooms and housekeeping',
                description: 'Allows updating room assignments and housekeeping statuses.',
                supportedScopes: ['company'],
                requiredAppSlot: self::APP_SLOT,
            ),
            new PermissionDefinition(
                key: 'hospitality.folios.read',
                domain: 'hospitality',
                title: 'Read guest folios',
                description: 'Allows viewing folio statements, charges, and tax breakdowns.',
                supportedScopes: ['company', 'own'],
                requiredAppSlot: self::APP_SLOT,
            ),
            new PermissionDefinition(
                key: 'hospitality.folios.write',
                domain: 'hospitality',
                title: 'Post folio charges',
                description: 'Allows posting room and ancillary service charges onto open folios.',
                supportedScopes: ['company'],
                requiredAppSlot: self::APP_SLOT,
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'hospitality.folios.checkout',
                domain: 'hospitality',
                title: 'Checkout guest folios',
                description: 'Allows closing folios, checking out guests, and emitting finance documents.',
                supportedScopes: ['company'],
                requiredAppSlot: self::APP_SLOT,
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'hospitality.rates.read',
                domain: 'hospitality',
                title: 'Read rate plans and seasonal rates',
                description: 'Allows viewing rate plans and seasonal pricing windows.',
                supportedScopes: ['company'],
                requiredAppSlot: self::APP_SLOT,
            ),
            new PermissionDefinition(
                key: 'hospitality.rates.manage',
                domain: 'hospitality',
                title: 'Manage seasonal rates',
                description: 'Allows creating and updating rate plans and seasonal pricing intervals.',
                supportedScopes: ['company'],
                requiredAppSlot: self::APP_SLOT,
                sensitive: true,
            ),
        ];
    }

    /**
     * @return list<RolePresetGrant>
     */
    public function rolePresetGrants(): array
    {
        return [
            new RolePresetGrant(
                presetSlug: 'hospitality_front_desk',
                permissionKeys: [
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
                assignByDefault: false,
            ),
            new RolePresetGrant(
                presetSlug: 'hospitality_revenue_manager',
                permissionKeys: [
                    'hospitality.availability.read',
                    'hospitality.bookings.read',
                    'hospitality.rooms.read',
                    'hospitality.folios.read',
                    'hospitality.rates.read',
                    'hospitality.rates.manage',
                ],
                assignByDefault: false,
            ),
            new RolePresetGrant(
                presetSlug: 'hospitality_general_manager',
                permissionKeys: [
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
                assignByDefault: false,
            ),
        ];
    }
}
