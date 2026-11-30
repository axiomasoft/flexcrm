<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

use Closure;

interface TransactionManagerPort
{
    public function verifyConnection(): void;

    public function refuseInsideTransaction(string $errorCode): void;

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work
     * @return TReturn
     */
    public function transaction(Closure $work): mixed;

    public function pinScope(?string $account = null, ?string $actor = null, ?string $company = null, ?string $role = null): void;
}
