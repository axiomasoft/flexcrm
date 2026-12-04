<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Contracts;

use FlexCrm\Verticals\Construction\Domain\Entities\Ks3Certificate;

interface Ks3CertificateRepository
{
    #[\NoDiscard]
    public function findById(string $accountId, string $companyId, string $certificateId): ?Ks3Certificate;

    /**
     * @return list<Ks3Certificate>
     */
    #[\NoDiscard]
    public function listBySite(string $accountId, string $companyId, string $siteId): array;

    public function save(Ks3Certificate $certificate): void;
}
