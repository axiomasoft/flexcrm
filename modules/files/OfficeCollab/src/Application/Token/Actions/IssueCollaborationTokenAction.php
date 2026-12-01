<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Application\Token\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\OfficeCollab\Contracts\CollabTokenDto;
use FlexCrm\Modules\OfficeCollab\Domain\Collaboration\DocumentDriveRepository;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\FourVector;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionVersionsRepository;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\CollaborationTariffRestriction;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\FilesRoomCredentials;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Collaboration\Configuration\CollaborationOptions;
use Vaulter\Collaboration\Contracts\HostUserResolver;
use Vaulter\Collaboration\RoomTokens;
use Vaulter\Documents\Access\CollaborationAccessPolicy;
use Vaulter\Documents\Data\Collaboration\CollaborationMode;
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
        $this->tariffs->requireFeature($scope->accountId);

        $token = $this->transaction->run($this->database->connection('pgsql'), $scope,
            function (Connection $db) use ($scope, $company, $node): CollabTokenDto {
                $subject = $this->users->find(new ActorRef('org_user', $scope->actorId)) ?? throw new AccessDeniedHttpException();
                $principal = Actor::user($subject);
                $drive = $this->documents->driveForNode($company, $node) ?? throw new NotFoundHttpException();
                $this->versions->lockForWrite($db, $company, [
                    PermissionScope::forVector('global'),
                    PermissionScope::forVector('drive', $drive),
                    PermissionScope::forVector('node', $node),
                    PermissionScope::forVector('subject', $scope->actorId, 'org_user'),
                ]);
                $mode = $this->holds->blocksDeletion($company, $drive, [$node])
                    ? CollaborationMode::Read : CollaborationMode::Write;
                $decision = $this->access->evaluateReference($principal, $drive, $node, $company, (string) Str::uuid(), $mode);
                $grant = $decision->grant;
                if ($grant->protocol !== 'yjs') {
                    throw new NotFoundHttpException();
                }
                $db->selectOne('SELECT files.collab_register_tariff_company()', [], false);
                $minted = $this->tokens->mint(
                    $grant->principal, $node, $drive, $company, $grant->generation, $grant->schemaVersion,
                    $grant->mode === CollaborationMode::Write, CollaborationOptions::JWT_PROTOCOL,
                    $grant->stateFormat, $grant->notAfter, profile: 'strict',
                );

                return new CollabTokenDto($this->credentials->bindScope($minted['token'], $scope), $minted['room'],
                    $minted['exp'], $minted['jti'], $minted['scope'], FourVector::fromClaim($minted['permissions_version']),
                    $this->options->hubUrl() ?? throw new \LogicException('Collaboration hub URL is required.'));
            });

        // A downgrade between the first tariff check and committing a new company registration.
        $this->tariffs->requireFeature($scope->accountId);

        return $token;
    }
}
