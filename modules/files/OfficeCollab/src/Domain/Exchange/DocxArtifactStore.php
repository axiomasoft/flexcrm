<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Exchange;

use FlexChassis\Kernel\Scope\ScopeContext;

interface DocxArtifactStore
{
    public function store(ScopeContext $scope, string $drive, string $operation, string $bytes, string $mime): string;

    public function read(ScopeContext $scope, string $blob): string;
}
