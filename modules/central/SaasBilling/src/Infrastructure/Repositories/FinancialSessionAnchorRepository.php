<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Repositories;

use FlexCrm\Modules\SaasBilling\Contracts\BillingScopeReference;
use FlexCrm\Modules\SaasBilling\Contracts\FinancialAdmissionAnchorPort;
use FlexCrm\Modules\SaasBilling\Contracts\RlsContextScopePort;
use Illuminate\Database\Connection;

final readonly class FinancialSessionAnchorRepository implements FinancialAdmissionAnchorPort
{
    public function __construct(private RlsContextScopePort $scope) {}

    public function current(BillingScopeReference $scope): array
    {
        return $this->scope->read($scope, static fn (Connection $db): array => (array) $db->selectOne(
            <<<'SQL'
                SELECT installation_ref AS "installationRef",
                       external_owner_session_ref AS "ownerSessionRef",
                       deployment_generation AS "deploymentGeneration",
                       external_attachment_generation AS "attachmentGeneration",
                       authority_epoch AS "authorityEpoch",
                       state
                  FROM billing.billium_financial_session
                 WHERE installation_ref = ?
                 ORDER BY epoch DESC
                 LIMIT 1
                SQL,
            [$scope->installationRef],
            false,
        ));
    }
}
