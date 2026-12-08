<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Str;

final class RenderActor extends User
{
    protected $keyType = 'string';
    public $incrementing = false;

    public function getMorphClass(): string
    {
        return 'org_user';
    }

    public function can($abilities, $arguments = []): bool
    {
        // This projected principal receives its drive abilities only from Vaulter grants.
        return false;
    }

    public static function forScope(ScopeContext $scope): self
    {
        if (!$scope->verifyBinding || $scope->binding === null || $scope->scopeMode->isSystem()
            || !Str::isUuid($scope->scopeId) || !Str::isUuid($scope->actorId) || !Str::isUuid($scope->activeRoleId)) {
            throw DocumentTemplatesProblems::fromCode('render_access_denied', 403);
        }

        return (new self())->forceFill(['id' => $scope->actorId]);
    }
}
