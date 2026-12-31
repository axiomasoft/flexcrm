<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Domain\Template;

use Flex\Kernel\Scope\ScopeContext;

interface TemplateActorGuard
{
    public function assertForScope(ScopeContext $scope): void;
}
