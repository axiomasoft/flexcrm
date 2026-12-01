<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Domain\Render;

use FlexChassis\Kernel\Scope\ScopeContext;

interface RenderArtifactStore
{
    public function save(ScopeContext $scope, RenderClaim $claim, RenderedArtifact $artifact, ?string $limitBytes, int $deadline): void;
}
