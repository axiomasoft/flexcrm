<?php

declare(strict_types=1);

namespace FlexCrm\Sdk;

/**
 * Contract for 1st-party Native Industry Verticals (`modules/verticals/<Name>`, schema `vert_<slug>`).
 * Enforces zero runtime DDL (schema pre-installed in Golden Template), zero vertical->vertical imports,
 * and mandatory per-seat / commercial slot gating (`app:<slug>`) with `owner_bypass_forbidden = true`.
 */
interface VerticalModuleContract extends ModuleManifest
{
    /**
     * Commercial tariff slot key (`app:<slug>`, e.g. `app:construction`, `app:hospitality`).
     */
    public function tariffSlot(): string;

    /**
     * Optional external collaborator seat slot (`app:<slug>_external`, e.g. `app:construction_external`).
     */
    public function externalCollaboratorSlot(): ?string;

    /**
     * Whether using vertical operations requires a personal assignment in `access.acc_app_seat_assignments`
     * even for `company_owner` (`true` for all per-seat verticals).
     */
    public function requiresPersonalAppSeat(): bool;

    /**
     * Lifecycle hook descriptor invoked on account-level enable/suspend/downgrade/offboard (0 DDL!).
     *
     * @return class-string|null
     */
    public function lifecycleHandler(): ?string;
}
