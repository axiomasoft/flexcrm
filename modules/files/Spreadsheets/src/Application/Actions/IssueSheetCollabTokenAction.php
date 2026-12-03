<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Actions;

use FlexCrm\Modules\Spreadsheets\Application\Dtos\IssueSheetCollabTokenInput;
use FlexCrm\Modules\Spreadsheets\Application\Dtos\SheetExecutionScope;
use FlexCrm\Modules\Spreadsheets\Application\Dtos\SheetPayloadOutput;
use FlexCrm\Modules\Spreadsheets\Application\Token\TariffEntitlementRestriction;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use FlexCrm\Modules\Spreadsheets\Domain\Token\SheetRoomTokenIssuer;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'files.sheets.collab_token', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Issue a realtime spreadsheet room collaboration token')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sheets/{node}/collab-token', successStatus: 201)]
#[RequiresPermission('files.sheet.edit')]
#[RequiresEntitlement(featureKey: 'files.sheets.enabled')]
final readonly class IssueSheetCollabTokenAction
{
    public function __construct(
        private SheetRoomTokenIssuer $rooms,
        private TariffEntitlementRestriction $tariffs,
        private IdleTransaction $idle,
        private ?SheetExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] IssueSheetCollabTokenInput $in, OperationContext $ctx): SheetPayloadOutput
    {
        $this->idle->assertIdle();
        $exec = $this->executionScope ?? throw SpreadsheetsProblems::fromCode('forbidden', 403);
        $scope = $exec->scope;

        $payload = $this->rooms->issueSession($scope, $exec->driveContext, $in->node);
        $this->tariffs->requireFeature($scope->accountId);
        if (is_string($payload['token'] ?? null)) {
            $payload['token'] = $this->rooms->bindTokenScope($payload['token'], $scope);
        }

        return new SheetPayloadOutput(['data' => $payload]);
    }
}
