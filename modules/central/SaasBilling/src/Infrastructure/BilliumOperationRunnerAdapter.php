<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure;

use Billium\Core\Contracts\Runner\OperationRunner;
use Billium\Core\Contracts\Runner\TransactionContext;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runner\OperationSpec;
use Billium\Core\Data\Runner\StoredOutcome;
use Billium\Core\Data\Runtime\FinancialAdmissionToken;
use Billium\Core\Enums\Runtime\FinancialMode;
use Closure;
use FlexCrm\Modules\SaasBilling\Application\VerifyAdmissionTokenHandler;
use FlexCrm\Modules\SaasBilling\Contracts\BillingOperationPort;
use FlexCrm\Modules\SaasBilling\Domain\BillingAdmissionDeniedException;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;
use InvalidArgumentException;
use LogicException;

final readonly class BilliumOperationRunnerAdapter implements BillingOperationPort, OperationRunner
{
    /**
     * @param Closure(): OperationRunner $runner
     * @param Closure(): CallerContext $callers
     * @param Closure(): VerifyAdmissionTokenHandler $admission
     * @param Closure(): ScopedFinancialSessionAdmission $sessions
     */
    public function __construct(
        private BillingConnections $connections,
        private Closure $runner,
        private Closure $callers,
        private Closure $admission,
        private Closure $sessions,
        private string $environment,
    ) {}

    public function execute(object $operation, Closure $transactionalWork): StoredOutcome
    {
        if (!$operation instanceof OperationSpec) {
            throw new InvalidArgumentException('A Billium operation requires an OperationSpec.');
        }

        return $this->run($operation, $transactionalWork);
    }

    public function run(OperationSpec $spec, Closure $body): StoredOutcome
    {
        $billing = $this->connections->billing();
        if ($billing->transactionLevel() !== 0) {
            throw new LogicException('The Billium operation runner requires a root transaction.');
        }
        $this->connections->assertRoot();

        $caller = ($this->callers)()->current();
        if ($spec->environment !== $this->environment || $caller->environment !== $spec->environment
            || $caller->sellerRef !== $spec->sellerRef) {
            throw new BillingAdmissionDeniedException('Operation scope is outside the authenticated caller grants.');
        }

        $runner = ($this->runner)();
        if (!$spec->mode->financial()) {
            return $runner->run($spec, $body);
        }
        $scope = new BillingScope(
            $caller->installationRef,
            $caller->sellerRef,
            $caller->environment,
            $spec->financialScope?->intentOwnerNamespace,
        );
        $claims = ($this->admission)()->handle($scope, $spec->mode->value);
        $claims['permittedModes'] = array_map(FinancialMode::from(...), $claims['permittedModes']);
        $token = new FinancialAdmissionToken(...$claims);

        return ($this->sessions)()->withToken($token, static fn (): StoredOutcome => $runner->run($spec, $body));
    }

    public function assertCurrent(TransactionContext $context, ?string $moduleId = null): void
    {
        ($this->runner)()->assertCurrent($context, $moduleId);
    }
}
