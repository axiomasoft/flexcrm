<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware;

use Closure;
use FlexChassis\Kernel\Database\TransactionState;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * S04 Data-Plane & External I/O barrier (`DB::transactionLevel() === 0`).
 *
 * Ensures no S3, ClamAV, or Wire RPC I/O is ever executed while holding an open database transaction
 * or PgBouncer transaction-pooled connection.
 */
final class IdleTxGuard
{
    public function __construct(private ?DatabaseManager $database = null) {}

    public function handle(Request $request, Closure $next): Response
    {
        $conn = $this->database?->connection('pgsql');
        self::assertZeroTransactions($conn);

        $response = $next($request);

        self::assertZeroTransactions($conn);

        return $response;
    }

    public static function assertZeroTransactions(?ConnectionInterface $db = null): void
    {
        if ($db !== null && TransactionState::isOpen($db)) {
            throw DocumentVaultProblems::fromCode(
                'transaction_active_during_io',
                503,
                retryable: true,
                detail: 'S04 violation: external I/O and Data-Plane streaming require DB::transactionLevel() === 0.',
            );
        }

        if (class_exists(\Illuminate\Support\Facades\DB::class, false)) {
            $facadeRoot = \Illuminate\Support\Facades\DB::getFacadeRoot();
            if ($facadeRoot !== null && \Illuminate\Support\Facades\DB::transactionLevel() !== 0) {
                throw DocumentVaultProblems::fromCode(
                    'transaction_active_during_io',
                    503,
                    retryable: true,
                    detail: 'S04 violation: external I/O and Data-Plane streaming require DB::transactionLevel() === 0.',
                );
            }
        }
    }
}
