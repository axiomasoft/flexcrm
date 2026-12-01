<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Projection\Actions;

use FlexCrm\Modules\Spreadsheets\Application\Token\TariffEntitlementRestriction;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetProjectionReaderPort;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetProjectionResultDto;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetRangeDto;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetScope;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Modules\Spreadsheets\Domain\Projection\SheetProjectionRepository;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransactionPort;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\SpreadsheetProblem;

final readonly class ReadSheetProjectionAction implements SheetProjectionReaderPort
{
    public function __construct(
        private TariffEntitlementRestriction $tariffs,
        private SheetProjectionRepository $projections,
        private IdleTransactionPort $transactions,
    ) {}

    public function read(SheetScope $scope, SheetTarget $target, SheetRangeDto $selection): SheetProjectionResultDto
    {
        $this->transactions->assertIdle();
        if ($scope->isSystem() || $scope->activeRoleId() === null || $target->actorType() !== 'org_user'
            || $scope->actorId() !== $target->actorId() || $scope->tenantId() !== $target->tenantId()) {
            throw new SpreadsheetProblem('forbidden', 403);
        }
        $this->tariffs->requireFeature($scope->accountId());

        return $this->projections->read($scope, $target, $selection);
    }
}
