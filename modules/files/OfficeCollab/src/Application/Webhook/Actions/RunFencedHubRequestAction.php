<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Application\Webhook\Actions;

use Closure;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\OfficeCollab\Application\Revocation\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\CollaborationTariffRestriction;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\FilesRoomCredential;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class RunFencedHubRequestAction
{
    public function __construct(
        private CollaborationTariffRestriction $tariffs,
        private OfficeFilesTransactionContext $transaction,
        private DatabaseManager $database,
        private FourVectorPermissionVersionService $versions,
        private LegalHoldRepository $holds,
    ) {}

    /** @template T
     *  @param Closure(): T $operation
     *  @return T
     */
    public function execute(FilesRoomCredential $room, bool $writesDocument, Closure $operation): mixed
    {
        $scope = $room->scope;
        $company = $scope->scopeId;
        $actor = $scope->actorId;
        if ($company === null || $actor === null) {
            throw new AccessDeniedHttpException();
        }
        $this->tariffs->requireFeature($scope->accountId);
        $call = $room->call;

        return $this->transaction->run($this->database->connection('pgsql'), $scope,
            function (Connection $db) use ($room, $company, $actor, $call, $writesDocument, $operation): mixed {
                $this->versions->assertCurrent($db, $company, $call->ref->driveId, $call->ref->nodeId,
                    $actor, 'org_user', $room->version);
                if ($writesDocument && (!$call->mayStore()
                    || $this->holds->blocksDeletion($company, $call->ref->driveId, [$call->ref->nodeId]))) {
                    throw new AccessDeniedHttpException();
                }

                return $operation();
            });
    }
}
