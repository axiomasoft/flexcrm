<?php

declare(strict_types=1);

namespace FlexCrm\Box\Operations;

use FlexCMS\Operations\Bus\OperationRouteResolver;
use FlexCMS\Runtime\Topology\CompiledTopology;

final readonly class BoxTopologyRouteResolver implements OperationRouteResolver
{
    public function __construct(
        private CompiledTopology $compiled,
    ) {}

    public function resolve(string $operationId): ?string
    {
        if (isset($this->compiled->routes[$operationId])) {
            return $this->compiled->routes[$operationId];
        }

        $bestPrefix = '';
        $bestTarget = null;
        foreach ($this->compiled->routes as $pattern => $target) {
            if (str_ends_with($pattern, '.*')) {
                $prefix = substr($pattern, 0, -1);
                if (str_starts_with($operationId, $prefix) && strlen($prefix) > strlen($bestPrefix)) {
                    $bestPrefix = $prefix;
                    $bestTarget = $target;
                }
            }
        }

        return $bestTarget;
    }

    public function isAllowedInTransaction(string $operationId): bool
    {
        return in_array($operationId, $this->compiled->allowInTransactionOperations, true);
    }
}
