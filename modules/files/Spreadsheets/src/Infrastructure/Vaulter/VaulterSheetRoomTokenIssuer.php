<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Domain\Token\SheetRoomTokenIssuer;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetTenantTransactions;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\SheetsRoomCredentials;
use Illuminate\Database\Connection;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Sheets\Realtime\WorkbookRoomSession;

final readonly class VaulterSheetRoomTokenIssuer implements SheetRoomTokenIssuer
{
    public function __construct(
        private WorkbookRoomSession $rooms,
        private SheetsRoomCredentials $credentials,
        private SheetTenantTransactions $transactions,
    ) {}

    public function issueSession(ScopeContext $scope, object $driveContext, string $nodeId): array
    {
        if (!$driveContext instanceof DriveContext) {
            throw SpreadsheetsProblems::fromCode('forbidden', 403);
        }

        $session = $this->transactions->run($scope, function (Connection $db) use ($driveContext, $nodeId) {
            if ($db->getDriverName() === 'pgsql') {
                $db->selectOne('SELECT files.collab_register_tariff_company()', [], false);
            }

            return $this->rooms->issue($driveContext, $nodeId);
        });

        return $session->toArray();
    }

    public function bindTokenScope(string $token, ScopeContext $scope): string
    {
        return $this->credentials->bindScope($token, $scope);
    }
}
