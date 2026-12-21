<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

/**
 * Safe, non-personnel subject projection exposed by Sales to Workflows for signing envelopes.
 *
 * Excludes any HR/personnel document contents (S11/S12) and provides only deal/contract
 * display metadata and authorized vault deep-link reference.
 */
interface SigningSubjectProjection
{
    /**
     * @return array{
     *     subjectKind: 'contract',
     *     subjectId: string,
     *     title: string,
     *     counterpartyName: string,
     *     vaultDeepLink: ?string,
     *     canViewVault: bool
     * }|null
     */
    public function projectContractSubject(string $companyId, string $actorId, string $subjectId): ?array;
}
