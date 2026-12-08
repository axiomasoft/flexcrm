<?php

declare(strict_types=1);

namespace App\Operations;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use Illuminate\Database\ConnectionInterface;

interface OperationResource
{
    public function prepare(CompiledOperationSpec $spec, ScopeContext $scope, array $input): PreparedAuthorization;
    public function revalidate(ConnectionInterface $db, PreparedAuthorization $grant): void;
    public function project(PreparedAuthorization $grant, array $payload): array;
}
