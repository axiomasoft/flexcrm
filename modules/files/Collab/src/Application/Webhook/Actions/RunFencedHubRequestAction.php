<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Webhook\Actions;

use Closure;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\Collab\Application\Revocation\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\CollaborationTariffRestriction;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\FilesRoomCredential;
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
        private ReadProjectWriteScopeClient $projects,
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

        $run = function (Connection $db) use ($room, $company, $actor, $call, $writesDocument, $operation): mixed {
            $this->versions->assertCurrent($db, $company, $call->ref->driveId, $call->ref->nodeId,
                $actor, 'org_user', $room->version);
            if ($writesDocument && (!$call->mayStore()
                || $this->holds->blocksDeletion($company, $call->ref->driveId, [$call->ref->nodeId]))) {
                throw new AccessDeniedHttpException();
            }

            return $operation();
        };

        return $writesDocument
            ? $this->projects->room($scope, $call->ref->driveId, $call->ref->nodeId, $run)
            : $this->transaction->run($this->database->connection('pgsql'), $scope, $run);
    }
}
