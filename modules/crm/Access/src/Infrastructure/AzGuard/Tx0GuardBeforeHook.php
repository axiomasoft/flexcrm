<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Contracts\Authorization\BeforeHook;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\BeforeResult;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use Closure;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use Illuminate\Database\ConnectionInterface;

/**
 * Live `AzGuard\Contracts\Authorization\BeforeHook` enforcing `S04` (`Tx0` authority isolation):
 * rejects any authorization evaluation initiated inside an open database transaction (`transactionLevel() > 0`)
 * with canonical `access.authority_in_open_transaction` (`legacyCode: authority_in_open_transaction`).
 */
final readonly class Tx0GuardBeforeHook implements BeforeHook, FiltersAccessQueries
{
    /**
     * @param ConnectionInterface|Closure(): int $transactionLevelProvider Connection or callable returning current DB transaction level
     */
    public function __construct(
        private ConnectionInterface|Closure $transactionLevelProvider,
    ) {}

    public function before(AccessRequest $request, EvaluationContext $context): BeforeResult
    {
        $this->assertTransactionLevelZero();

        return BeforeResult::Continue;
    }

    public function predicate(
        AccessRequest $request,
        string $resourceType,
        EvaluationContext $context,
        Grant|RoleContribution|null $contribution = null,
    ): AccessPredicate {
        $this->assertTransactionLevelZero();

        return AccessPredicate::beforeResult(BeforeResult::Continue);
    }

    private function assertTransactionLevelZero(): void
    {
        $level = $this->transactionLevelProvider instanceof Closure
            ? (int) ($this->transactionLevelProvider)()
            : $this->transactionLevelProvider->transactionLevel();

        if ($level > 0) {
            throw AccessControlProblems::authorityInOpenTransaction(
                sprintf('Authorization evaluation in Tx0 is forbidden while DB transaction level is %d (S04).', $level),
            );
        }
    }
}
