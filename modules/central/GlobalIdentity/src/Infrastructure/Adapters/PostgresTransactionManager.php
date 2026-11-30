<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters;

use Closure;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityDatabase;
use Illuminate\Database\Connection;

final readonly class PostgresTransactionManager implements TransactionManagerPort
{
    public function __construct(private IdentityDatabase $database) {}

    public function verifyConnection(): void
    {
        $this->database->connection();
    }

    public function refuseInsideTransaction(string $errorCode): void
    {
        $this->database->refuseInsideTransaction($errorCode);
    }

    public function transaction(Closure $work): mixed
    {
        return $this->database->transaction(static fn (Connection $_db): mixed => $work());
    }

    public function pinScope(?string $account = null, ?string $actor = null, ?string $company = null, ?string $role = null): void
    {
        $this->database->pin($this->database->connection(), $account, $actor, $company, $role);
    }
}
