<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts;

use Closure;

interface MemberAuthority
{
    public const string OWNER_ROLE = 'company_owner';
    public const string ADMIN_ROLE = 'company_admin';

    public const array LEGACY_SEAT_PRESETS = [
        self::OWNER_ROLE => 'system.account_owner',
        self::ADMIN_ROLE => 'system.company_admin',
    ];

    /** Only an active system assignment with a current seat grant can attest a legacy slug. */
    public function seatPreset(array $claims): ?string;

    /** Prepare at Tx0. The returned projection must revalidate inside the owner commit. */
    public function prepare(AccessProof $proof, string $permission, ?array $input = null): Closure;

    /** Prepare at Tx0 and resolve scoped, assignable role options inside the owner read transaction. */
    public function prepareRoleOptions(AccessProof $proof): Closure;

    public function assertAssignable(string $company, string $role): void;

    public function grant(string $company, string $user, string $role, ?string $department, string $invitation): void;

    public function preview(string $company, string $user): array;

    public function versions(string $company, array $users): array;

    public function verifyRemoval(array $claims, string $user, int $sessionEpoch, string $sessionKey): void;

    public function revoke(string $company, string $user): int;
}
