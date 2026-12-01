<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Infrastructure;

use FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\{OfficeExecutionScope, TariffEntitlementRestriction};
use FlexCrm\Modules\OfficeAiBridge\Application\{CurrentOfficeRun, OfficeRunAuthority};
use Vaulter\Ai\Core\Contracts\ResumableOfficeExecutor;
use Vaulter\Ai\Core\Data\{CallContext, OfficeRun};
use Vaulter\Ai\Core\Exceptions\OfficeException;

final readonly class GuardedOfficeExecutor implements ResumableOfficeExecutor
{
    public function __construct(
        private ResumableOfficeExecutor $executor,
        private OfficeExecutionScope $scope,
        private TariffEntitlementRestriction $tariffs,
        private OfficeRunAuthority $authority,
        private CurrentOfficeRun $current,
    ) {}

    public function key(): string
    {
        return $this->executor->key();
    }

    public function dispatch(CallContext $context, array $payload): void
    {
        $this->tariffs->assert($this->scope->current(), $context);
        $runId = $payload['run_id'] ?? null;
        if (count($payload) !== 1 || !is_string($runId)) {
            throw OfficeException::invalidInput('Office dispatch requires a persisted run reference.');
        }
        $this->executeRun($context, $runId);
    }

    public function executeRun(CallContext $context, string $runId): OfficeRun
    {
        $principal = $this->scope->current();
        $this->tariffs->assert($principal, $context);
        $run = $this->authority->runtime($principal, $runId);
        if ($run->runId !== $runId) {
            throw OfficeException::resourceUnavailable();
        }

        return $this->current->within($run, fn (): OfficeRun => $this->executor->executeRun($context, $runId));
    }
}
