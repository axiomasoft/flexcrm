<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

interface FiniteGrantStore
{
    public static function allowsDispatch(bool $dispatchAuthorized, bool $replayed, bool $localCasAcquired): bool;

    /** @return list<object> */
    public function sweep(int $limit = 100): array;
}
