<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Dtos;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;

final readonly class FilesExecutionScope
{
    public function __construct(
        public ScopeContext $scope,
        public object $actor,
        public ?int $uploadLength = null,
        public ?VaultScope $vaultScope = null,
    ) {}
}
