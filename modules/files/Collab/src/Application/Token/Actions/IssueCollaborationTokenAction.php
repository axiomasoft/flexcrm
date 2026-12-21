<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Token\Actions;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use FlexCrm\Modules\Collab\Contracts\CollabTokenDto;
use FlexCrm\Modules\Collab\Domain\Collaboration\DocumentDriveRepository;
use FlexCrm\Modules\Collab\Domain\Revocation\FourVector;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionVersionsRepository;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\CollaborationTariffRestriction;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\FilesRoomCredentials;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Collaboration\Configuration\CollaborationOptions;
use Vaulter\Collaboration\Contracts\HostUserResolver;
use Vaulter\Collaboration\RoomTokens;
use Vaulter\Documents\Access\CollaborationAccessPolicy;
use Vaulter\Documents\Actions\Documents\ChangeDocumentWriteModeAction;
use Vaulter\Documents\Data\Collaboration\CollaborationMode;
use Vaulter\Documents\Enums\Documents\DocumentWriteMode;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\ValueObjects\Access\Actor;
use Vaulter\ValueObjects\Access\ActorRef;

final readonly class IssueCollaborationTokenAction
{
    public function __construct(
        private CollaborationTariffRestriction $tariffs,
        private OfficeFilesTransactionContext $transaction,
        private DatabaseManager $database,
        private DocumentDriveRepository $documents,
        private PermissionVersionsRepository $versions,
        private CollaborationAccessPolicy $access,
        private LegalHoldRepository $holds,
        private RoomTokens $tokens,
        private FilesRoomCredentials $credentials,
        private CollaborationOptions $options,
        private HostUserResolver $users,
        private ?ReadProjectWriteScopeClient $projects = null,
        private ?ChangeDocumentWriteModeAction $changeWriteMode = null,
        private ?StateMachineSqlGuard $stateGuard = null,
    ) {}

    public function execute(ScopeContext $scope, Authorizable $actor, string $node): CollabTokenDto
    {
        $company = $scope->scopeId;
        if (!$actor instanceof Authenticatable || $scope->scopeMode->isSystem() || !PermissionScope::isUuid($scope->activeRoleId)
            || !PermissionScope::isUuid($company) || !PermissionScope::isUuid($scope->actorId)
            || $scope->binding?->recoveryGeneration === null || (string) $actor->getAuthIdentifier() !== $scope->actorId) {
            throw new AccessDeniedHttpException();
        }
        if (!PermissionScope::isUuid($node)) {
            throw new NotFoundHttpException();
        }
        $write = !$actor instanceof FilesDrivePrincipal || ($actor->can(FilesDrivePrincipal::WRITE) && $actor->seatPoolEpoch !== null);
        if ($actor instanceof FilesDrivePrincipal && !$write && !$actor->can(FilesDrivePrincipal::READ)) {
            throw new AccessDeniedHttpException();
        }
        $this->tariffs->requireFeature($scope->accountId);

        $db = $this->database->connection('pgsql');
        $operation = function (Connection $db) use ($scope, $company, $node, $write, $actor): CollabTokenDto {
                if ($actor instanceof FilesDrivePrincipal) {
                    $actor->assertCurrent($db);
                }
                $subject = $actor instanceof FilesDrivePrincipal ? $actor : ($this->users->find(new ActorRef('org_user', $scope->actorId)) ?? throw new AccessDeniedHttpException());
                $principal = Actor::user($subject);
                $drive = $this->documents->driveForNode($company, $node) ?? throw new NotFoundHttpException();
                $this->versions->lockForWrite($db, $company, [
                    PermissionScope::forVector('global'),
                    PermissionScope::forVector('drive', $drive),
                    PermissionScope::forVector('node', $node),
                    PermissionScope::forVector('subject', $scope->actorId, 'org_user'),
                ]);
                $mode = !$write || $this->holds->blocksDeletion($company, $drive, [$node])
                    ? CollaborationMode::Read : CollaborationMode::Write;
                $decision = $this->access->evaluateReference($principal, $drive, $node, $company, (string) Str::uuid(), $mode);
                $grant = $decision->grant;
                if ($grant->protocol !== 'yjs') {
                    throw new NotFoundHttpException();
                }
                if ($grant->mode === CollaborationMode::Write) {
                    $storage = Drive::on($db->getName())->useWritePdo()->where('tenant_id', $company)->find($drive);
                    if ($storage !== null) {
                        $driveContext = DriveContext::for($storage, $principal, (string) Str::uuid7());
                        [, $lockedNode, $document] = $this->access->evaluateForSession($driveContext, $node, $grant->schemaVersion);
                        if ($document->write_mode === DocumentWriteMode::Snapshot) {
                            $switcher = $this->changeWriteMode ?? app(ChangeDocumentWriteModeAction::class);
                            $guard = $this->stateGuard ?? app(StateMachineSqlGuard::class);
                            $decision = $guard->runGuarded(
                                'vaulter.document.journal',
                                ['files.v_collaboration_commands', 'files.v_documents', 'files.v_document_revisions'],
                                static fn () => $switcher->execute($driveContext, $lockedNode, $document->collab_epoch, $document->state_version, $grant->schemaVersion),
                                $db,
                            );
                            $grant = $decision->grant;
                        }
                    }
                }
                $db->selectOne('SELECT files.collab_register_tariff_company()', [], false);
                $minted = $this->tokens->mint(
                    new ActorRef('org_user', $scope->actorId), $node, $drive, $company, $grant->generation, $grant->schemaVersion,
                    $grant->mode === CollaborationMode::Write, CollaborationOptions::JWT_PROTOCOL,
                    $grant->stateFormat, $grant->notAfter, profile: 'strict',
                );

                return new CollabTokenDto($this->credentials->bindScope($minted['token'], $scope), $minted['room'],
                    $minted['exp'], $minted['jti'], $minted['scope'], FourVector::fromClaim($minted['permissions_version']),
                    $this->options->hubUrl() ?? throw new \LogicException('Collaboration hub URL is required.'));
            };
        if ($actor instanceof FilesDrivePrincipal) {
            $projects = $this->projects ?? throw new AccessDeniedHttpException();
            $drive = $this->transaction->run($db, $scope, fn () => $this->documents->driveForNode($company, $node)) ?? throw new NotFoundHttpException();
            $token = $this->retryLockNotAvailable(
                static fn (): CollabTokenDto => $write
                    ? $projects->room($scope, $drive, $node, $operation)
                    : $projects->read($scope, $drive, $operation),
            );
        } else {
            $token = $this->transaction->run($db, $scope, $operation);
        }

        // A downgrade between the first tariff check and committing a new company registration.
        $this->tariffs->requireFeature($scope->accountId);

        return $token;
    }

    /**
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function retryLockNotAvailable(callable $call): mixed
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $call();
            } catch (QueryException $e) {
                $sqlState = $e->errorInfo[0] ?? $e->getCode();
                if ($sqlState !== '55P03' || $attempt >= 25) {
                    throw $e;
                }
                usleep(random_int(50_000, 120_000));
            }
        }
    }
}
