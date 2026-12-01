<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldPlacement;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\OfficeCollab\Application\Revocation\Services\FourVectorPermissionVersionService;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class PublishCollaborationLegalHold implements LegalHoldRepository
{
    public function __construct(
        private LegalHoldRepository $holds,
        private OfficeFilesTransactionContext $transaction,
        private DatabaseManager $database,
        private FourVectorPermissionVersionService $versions,
    ) {}

    public function blocksDeletion(string $company, string $drive, array $nodes): bool
    {
        return $this->holds->blocksDeletion($company, $drive, $nodes);
    }

    public function place(ScopeContext $scope, LegalHoldPlacement $hold): string
    {
        $id = $this->holds->place($scope, $hold);
        try {
            $this->transaction->run($this->database->connection('pgsql'), $scope,
                fn (Connection $db) => $this->versions->publishPendingAfterCommit($db, $scope->scopeId));
        } catch (Throwable $failure) {
            // The hold and its permission versions are already committed.
            Log::warning('Collaboration control for a legal hold is pending delivery.', ['failure' => $failure::class]);
        }

        return $id;
    }
}
