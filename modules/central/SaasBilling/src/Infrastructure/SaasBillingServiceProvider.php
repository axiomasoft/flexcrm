<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure;

use Billium\Core\BilliumCoreServiceProvider;
use Billium\Core\Contracts\Runner\OperationRunner;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Contracts\Runtime\FinancialSessionAdmission;
use FlexCrm\Modules\SaasBilling\Application\Actions\VerifyAdmissionTokenAction;
use FlexCrm\Modules\SaasBilling\Application\VerifyAdmissionTokenHandler;
use FlexCrm\Modules\SaasBilling\Contracts\BillingOperationPort;
use FlexCrm\Modules\SaasBilling\Contracts\FinancialAdmissionAnchorPort;
use FlexCrm\Modules\SaasBilling\Contracts\FinancialAdmissionPort;
use FlexCrm\Modules\SaasBilling\Contracts\RlsContextScopePort;
use FlexCrm\Modules\SaasBilling\Domain\FinancialAdmissionGuard;
use FlexCrm\Modules\SaasBilling\Infrastructure\Repositories\FinancialSessionAnchorRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Symfony\Component\Clock\NativeClock;

final class SaasBillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $config = $this->app['config'];
        // BilliumOptions has a closed vendor schema. Keep host environment in the cached host config.
        $environment = $config->get('billium.environment', $config->get('saas_billing.environment'));
        if (!in_array($environment, ['test', 'live'], true)) {
            throw new RuntimeException('Billing requires an explicit test or live environment.');
        }
        $config->set('saas_billing.environment', $environment);
        $config->set('billium', array_diff_key($config->get('billium'), ['environment' => true]));
        $processRef = $config->get('saas_billing.process_ref', env('BILLIUM_PROCESS_REF', ''));
        if (!is_string($processRef)) {
            throw new RuntimeException('BILLIUM_PROCESS_REF must be a string.');
        }
        $config->set('saas_billing.process_ref', $processRef);

        $this->app->scoped(ScopedFinancialSessionAdmission::class);
        $this->app->alias(ScopedFinancialSessionAdmission::class, FinancialSessionAdmission::class);
        $this->app->register(BilliumCoreServiceProvider::class);

        $this->app->bind(FinancialAdmissionPort::class, FileSecretsAdmissionTokenProvider::class);
        $this->app->bind(FinancialAdmissionAnchorPort::class, FinancialSessionAnchorRepository::class);
        $this->app->bind(VerifyAdmissionTokenAction::class, static fn (Application $app) => new VerifyAdmissionTokenAction(
            $app->make(FinancialAdmissionPort::class),
            $app->make(FinancialAdmissionAnchorPort::class),
            new FinancialAdmissionGuard(),
            new NativeClock(),
            $processRef,
        ));
        $this->app->bind(RlsContextScopePort::class, static fn (Application $app) => new BilliumRlsSessionBridge(
            $app->make(BillingConnections::class),
            $app->make(CallerContext::class),
            $environment,
        ));
        $this->app->extend(OperationRunner::class, static fn (OperationRunner $runner, Application $app) => new BilliumOperationRunnerAdapter(
            $app->make(BillingConnections::class),
            static fn (): OperationRunner => $runner,
            static fn (): CallerContext => $app->make(CallerContext::class),
            static fn (): VerifyAdmissionTokenHandler => $app->make(VerifyAdmissionTokenHandler::class),
            static fn (): ScopedFinancialSessionAdmission => $app->make(ScopedFinancialSessionAdmission::class),
            $environment,
        ));
        $this->app->alias(OperationRunner::class, BillingOperationPort::class);
    }
}
