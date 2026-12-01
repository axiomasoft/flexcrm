<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure;

use Billium\Core\BilliumCoreServiceProvider;
use Billium\Core\Contracts\Runner\OperationRunner;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Contracts\Runtime\FinancialSessionAdmission;
use Billium\Core\Database\BilliumSchemaSetProvider;
use Billium\Core\Database\ExecutionSchemaSetProvider;
use FlexCrm\Modules\SaasBilling\Application\VerifyAdmissionTokenHandler;
use FlexCrm\Modules\SaasBilling\Contracts\BillingOperationPort;
use FlexCrm\Modules\SaasBilling\Contracts\FinancialAdmissionPort;
use FlexCrm\Modules\SaasBilling\Contracts\RlsContextScopePort;
use FlexCrm\Modules\SaasBilling\Domain\FinancialAdmissionGuard;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Symfony\Component\Clock\NativeClock;

final class SaasBillingServiceProvider extends ServiceProvider
{
    /** @return list<string> */
    public static function schemaMigrationPaths(): array
    {
        return array_map(static fn ($set): string => $set->path, [
            ...(new BilliumSchemaSetProvider())->sets(),
            ...(new ExecutionSchemaSetProvider())->sets(),
        ]);
    }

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

        $this->app->scoped(FileSecretsAdmissionTokenProvider::class);
        $this->app->alias(FileSecretsAdmissionTokenProvider::class, FinancialSessionAdmission::class);
        $this->app->register(BilliumCoreServiceProvider::class);

        $this->app->alias(FileSecretsAdmissionTokenProvider::class, FinancialAdmissionPort::class);
        $this->app->bind(VerifyAdmissionTokenHandler::class, static fn (Application $app) => new VerifyAdmissionTokenHandler(
            $app->make(FinancialAdmissionPort::class),
            new FinancialAdmissionGuard(),
            new NativeClock(),
            $processRef,
        ));
        $this->app->bind(RlsContextScopePort::class, static fn (Application $app) => new BilliumRlsSessionBridge(
            $app->make(DatabaseManager::class),
            $app->make(CallerContext::class),
            $environment,
        ));
        $this->app->extend(OperationRunner::class, static fn (OperationRunner $runner, Application $app) => new BilliumOperationRunnerAdapter(
            $app->make(DatabaseManager::class),
            static fn (): OperationRunner => $runner,
            static fn (): CallerContext => $app->make(CallerContext::class),
            static fn (): VerifyAdmissionTokenHandler => $app->make(VerifyAdmissionTokenHandler::class),
            static fn (): FileSecretsAdmissionTokenProvider => $app->make(FileSecretsAdmissionTokenProvider::class),
            $environment,
        ));
        $this->app->alias(OperationRunner::class, BillingOperationPort::class);
    }
}
