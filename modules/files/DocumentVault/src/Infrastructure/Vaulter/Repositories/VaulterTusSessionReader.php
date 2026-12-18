<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Drive\Actions\Uploads\CompleteUploadAction;
use Vaulter\Drive\Enums\Uploads\UploadProtocol;
use Vaulter\Drive\Enums\Uploads\UploadStatus;
use Vaulter\Drive\Models\Uploads\UploadSession;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\ValueObjects\Access\Actor;

final readonly class VaulterTusSessionReader
{
    public function __construct(private CompleteUploadAction $authorization) {}

    /** @return array{UploadSession, DriveContext} */
    public function authorize(ScopeContext $scope, object $actor, string $upload, bool $lock = false): array
    {
        $identity = self::actor($scope, $actor);
        $query = UploadSession::query()->with('storage')->where('tenant_id', $scope->scopeId)->where('upload_id', $upload);
        $session = ($lock ? $query->lockForUpdate() : $query)->first();
        if (!$session instanceof UploadSession || $session->protocol !== UploadProtocol::Tus
            || $session->storage === null || $session->storage->disk !== 'vaulter_s3') {
            throw new NotFoundHttpException();
        }
        if ($session->target_node_id !== null && $actor instanceof \FlexCrm\Files\FilesDrivePrincipal
            && !$actor->mayUploadRevision((string) $session->target_node_id)) {
            throw new NotFoundHttpException();
        }
        $context = DriveContext::for($session->storage, $identity, (string) Str::uuid7());
        $this->authorization->authorizeSession($context, $session);

        return [$session, $context];
    }

    public static function actor(ScopeContext $scope, object $actor): Actor
    {
        if (!$actor instanceof Authorizable) {
            throw new NotFoundHttpException();
        }
        $identity = Actor::user($actor);
        if ($scope->activeRoleId === null || $scope->actorId === null || $scope->actorId !== (string) $identity->ref()->id) {
            throw new NotFoundHttpException();
        }

        return $identity;
    }

    public static function requireUnexpired(UploadSession $session): void
    {
        if ($session->expires_at === null || $session->expires_at <= new \DateTimeImmutable() || $session->status === UploadStatus::Expired) {
            throw new UploadRefusal('upload_session_expired', 422);
        }
    }
}
