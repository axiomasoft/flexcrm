<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Infrastructure\Security;

use Closure;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexCrm\Modules\SavedViews\Domain\Contracts\TransactionBoundaryGuard;
use Illuminate\Database\ConnectionInterface;

/**
 * Infrastructure adapter enforcing `ExternalIoGuard::assertOutsideTransaction()` (`S04`)
 * without exposing `ConnectionInterface` into `Domain\Contracts` or `Application`.
 */
final readonly class ExternalIoTransactionBoundaryGuard implements TransactionBoundaryGuard
{
    /**
     * @param ConnectionInterface|(Closure(): ?ConnectionInterface)|null $dbConnection
     */
    public function __construct(
        private ConnectionInterface|Closure|null $dbConnection = null,
    ) {}

    public function assertOutsideTransaction(string $sinkName): void
    {
        $conn = $this->dbConnection instanceof Closure
            ? ($this->dbConnection)()
            : $this->dbConnection;

        if ($conn instanceof ConnectionInterface) {
            ExternalIoGuard::assertOutsideTransaction($conn, $sinkName);
        }
    }
}
