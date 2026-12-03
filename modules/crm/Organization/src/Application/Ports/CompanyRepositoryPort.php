<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

use FlexCrm\Modules\Organization\Contracts\Data\CompanyNode;

interface CompanyRepositoryPort
{
    public function findById(string $companyId): ?CompanyNode;

    /**
     * @return list<CompanyNode>
     */
    public function findSubtree(string $rootPath): array;

    public function insert(CompanyNode $company): void;

    /**
     * @param  array<string, string>  $pathRewrites  Map of company_id => new ltree path
     */
    public function updatePaths(string $movedCompanyId, ?string $newParentCompanyId, array $pathRewrites): int;

    /**
     * @param  array<string, mixed>  $changes
     */
    public function updateMetadata(string $companyId, array $changes): int;

    public function versionSequence(string $companyId): int;

    public function softDelete(string $companyId): bool;

    public function currentOrgEpoch(): int;
}
