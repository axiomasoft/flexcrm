<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Ports;

interface AuditLogRepositoryPort
{
    /**
     * @param list<string> $columns
     * @return list<object>
     */
    public function fetchCompanyPage(
        object $db,
        string $accountId,
        string $companyId,
        array $columns,
        int $limit,
        ?string $before,
    ): array;
}
