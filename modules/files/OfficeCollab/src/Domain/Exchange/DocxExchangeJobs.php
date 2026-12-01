<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Exchange;

use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Contracts\Auth\Access\Authorizable;

interface DocxExchangeJobs
{
    public function source(ScopeContext $scope, Authorizable $actor, string $node, string $kind): DocxSource;

    public function replay(ScopeContext $scope, Authorizable $actor, string $node, string $kind, string $key, string $digest): ?DocxJob;

    public function register(
        ScopeContext $scope, Authorizable $actor, string $node, string $job, string $kind, string $key,
        string $digest, string $blob, DocxSource $source,
    ): DocxJob;

    public function status(ScopeContext $scope, Authorizable $actor, string $node, string $job): DocxJob;

    public function claim(ScopeContext $scope, string $job): ?DocxClaim;

    public function finish(ScopeContext $scope, DocxClaim $claim, ?string $output, ?string $error): void;
}
