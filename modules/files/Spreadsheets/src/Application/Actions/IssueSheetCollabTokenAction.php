<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Actions;

use FlexCrm\Modules\Spreadsheets\Application\Dtos\IssueSheetCollabTokenInput;
use FlexCrm\Modules\Spreadsheets\Application\Dtos\SheetExecutionScope;
use FlexCrm\Modules\Spreadsheets\Application\Dtos\SheetPayloadOutput;
use FlexCrm\Modules\Spreadsheets\Application\Token\TariffEntitlementRestriction;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetTenantTransactions;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\SheetsRoomCredentials;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\Connection;
use Vaulter\Sheets\Realtime\WorkbookRoomSession;

#[Operation(id: 'files.sheets.collab-token', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Issue a realtime spreadsheet room collaboration token')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sheets/{node}/collab-token', successStatus: 201)]
#[RequiresPermission('files.sheet.edit')]
#[RequiresEntitlement(featureKey: 'files.sheets.enabled')]
final readonly class IssueSheetCollabTokenAction
{
    public function __construct(
        private WorkbookRoomSession $rooms,
        private SheetsRoomCredentials $credentials,
        private TariffEntitlementRestriction $tariffs,
        private SheetTenantTransactions $transactions,
        private IdleTransaction $idle,
        private ?SheetExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] IssueSheetCollabTokenInput $in, OperationContext $ctx): SheetPayloadOutput
    {
        $this->idle->assertIdle();
        $exec = $this->executionScope ?? throw SpreadsheetsProblems::fromCode('forbidden', 403);
        $scope = $exec->scope;
        $context = $exec->driveContext;
        $node = $in->node;

        $session = $this->transactions->run($scope, function (Connection $db) use ($context, $node) {
            if ($db->getDriverName() === 'pgsql') {
                $db->selectOne('SELECT files.collab_register_tariff_company()', [], false);
            }

            return $this->rooms->issue($context, $node);
        });
        $this->tariffs->requireFeature($scope->accountId);
        $payload = $session->toArray();
        if (is_string($payload['token'] ?? null)) {
            $payload['token'] = $this->credentials->bindScope($payload['token'], $scope);
        }

        return new SheetPayloadOutput(['data' => $payload]);
    }
}
