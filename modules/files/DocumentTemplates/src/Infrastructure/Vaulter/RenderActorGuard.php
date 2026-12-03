<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateActorGuard;

final class RenderActorGuard implements TemplateActorGuard
{
    public function assertForScope(ScopeContext $scope): void
    {
        RenderActor::forScope($scope);
    }
}
