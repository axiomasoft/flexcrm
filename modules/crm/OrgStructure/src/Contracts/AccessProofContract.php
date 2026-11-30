<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Contracts;

/**
 * Pure cross-module admission proof contract implemented by OrgAccessProof.
 */
interface AccessProofContract
{
    public const string REQUEST_ATTRIBUTE = 'FlexCrm\\Modules\\OrgStructure\\Presentation\\Http\\Requests\\OrgAccessProof';

    public function allows(string $capability): bool;

    public function accountId(): string;

    public function companyId(): string;

    public function actorId(): string;

    public function roleId(): string;

    public function principalType(): string;

    public function principalId(): string;

    public function accessEpoch(): int;

    public function policyEpoch(): int;

    public function orgEpoch(): int;

    /** @return list<string> */
    public function effectivePermissions(): array;

    /** @return list<string> */
    public function tokenAbilities(): array;

    public function sessionEpoch(): int;

    public function roleRevision(): int;

    public function sessionKey(): ?string;

    /** @return list<string> */
    public function assignableRoleIds(): array;
}
