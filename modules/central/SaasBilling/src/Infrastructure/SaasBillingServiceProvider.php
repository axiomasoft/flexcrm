<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure;

use Billium\Core\BilliumCoreServiceProvider;
use Billium\Core\Contracts\Runner\OperationRunner;
use Billium\Core\Contracts\Runtime\{CallerContext, FinancialSessionAdmission};
use Billium\Core\Database\{BilliumSchemaSetProvider, ExecutionSchemaSetProvider};
use Billium\Documents\Contracts\{DocumentRenderer, DocumentStorage, DocumentTaxSnapshotPort};
use Billium\Execution\Contracts\{CallbackPayloadArchive, MerchantCredentials, PaymentDrivers, ProviderAbsenceVerifier};
use Billium\Execution\Contracts\Fiscal\FiscalDrivers;
use Billium\Rating\Contracts\TaxSnapshotPort;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\SaasBilling\Application\VerifyAdmissionTokenHandler;
use FlexCrm\Modules\SaasBilling\Contracts\{BillingOperationPort, FinancialAdmissionPort, RlsContextScopePort, SubscriptionSchedulePort, UsageRelayPort};
use FlexCrm\Modules\SaasBilling\Domain\FinancialAdmissionGuard;
use FlexCrm\Modules\SaasBilling\Infrastructure\Documents\{TypstClosingDocumentRenderer, VaulterBillingDocumentStoreAdapter};
use FlexCrm\Modules\SaasBilling\Infrastructure\Fiscal\Ffd12CloudKktFiscalDriver;
use FlexCrm\Modules\SaasBilling\Infrastructure\Jobs\{RelayBillableFeedJob, RunBilliumScheduleCycleJob};
use FlexCrm\Modules\SaasBilling\Infrastructure\Payment\{FileSecretsMerchantCredentialsAdapter, RuPspPaymentDriver, UtcMicrosProviderAbsenceVerifier, VaulterCallbackPayloadArchiveAdapter};
use FlexCrm\Modules\SaasBilling\Infrastructure\Schedule\BilliumScheduleAdapter;
use FlexCrm\Modules\SaasBilling\Infrastructure\Tax\{RuBillingTaxSnapshotAdapter, RuDocumentTaxSnapshotAdapter};
use FlexCrm\Modules\SaasBilling\Infrastructure\Usage\BillableFeedRelayAdapter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

final class SaasBillingServiceProvider extends ServiceProvider
{
    public static function schemaMigrationPaths(): array
    {
        return array_map(static fn ($set): string => $set->path,
            [...(new BilliumSchemaSetProvider())->sets(), ...(new ExecutionSchemaSetProvider())->sets()]);
    }

    public function register(): void
    {
        $config = $this->app['config'];
        $environment = $config->get('billium.environment', $config->get('saas_billing.environment'));
        if (!in_array($environment, ['test', 'live'], true)) {
            throw new \RuntimeException('Billing requires an explicit test or live environment.');
        }
        $config->set('saas_billing.environment', $environment);
        $config->set('billium', array_diff_key($config->get('billium'), ['environment' => true]));
        $processRef = $config->get('saas_billing.process_ref', env('BILLIUM_PROCESS_REF', ''));
        if (!is_string($processRef)) {
            throw new \RuntimeException('BILLIUM_PROCESS_REF must be a string.');
        }
        $config->set('saas_billing.process_ref', $processRef);
        $this->app->bindIf(ClockInterface::class, NativeClock::class);
        $this->app->scoped(FileSecretsAdmissionTokenProvider::class);
        $this->app->alias(FileSecretsAdmissionTokenProvider::class, FinancialSessionAdmission::class);
        $this->app->register(BilliumCoreServiceProvider::class);
        $this->app->alias(FileSecretsAdmissionTokenProvider::class, FinancialAdmissionPort::class);
        $this->app->bind(VerifyAdmissionTokenHandler::class, static fn (Application $app) => new VerifyAdmissionTokenHandler(
            $app->make(FinancialAdmissionPort::class), new FinancialAdmissionGuard(), $app->make(ClockInterface::class), $processRef,
        ));
        $this->app->bind(RlsContextScopePort::class, static fn (Application $app) => new BilliumRlsSessionBridge(
            $app->make(DatabaseManager::class), $app->make(CallerContext::class), $environment,
        ));
        $this->app->extend(OperationRunner::class, static fn (OperationRunner $runner, Application $app) => new BilliumOperationRunnerAdapter(
            $app->make(DatabaseManager::class),
            static fn (): OperationRunner => $runner,
            static fn (): CallerContext => $app->make(CallerContext::class),
            static fn (): VerifyAdmissionTokenHandler => $app->make(VerifyAdmissionTokenHandler::class),
            static fn (): FileSecretsAdmissionTokenProvider => $app->make(FileSecretsAdmissionTokenProvider::class), $environment,
        ));
        $this->app->alias(OperationRunner::class, BillingOperationPort::class);
        $this->app->bind(UsageRelayPort::class, BillableFeedRelayAdapter::class);
        $this->app->bind(SubscriptionSchedulePort::class, BilliumScheduleAdapter::class);
        $this->app->bind(VaulterBillingDocumentStoreAdapter::class, VaulterBillingDocumentStoreAdapter::fromApplication(...));
        $this->app->bind(TaxSnapshotPort::class, RuBillingTaxSnapshotAdapter::class);
        $this->app->bind(DocumentTaxSnapshotPort::class, RuDocumentTaxSnapshotAdapter::class);
        $this->app->bind(MerchantCredentials::class, FileSecretsMerchantCredentialsAdapter::class);
        $this->app->bind(PaymentDrivers::class, RuPspPaymentDriver::class);
        $this->app->bind(FiscalDrivers::class, Ffd12CloudKktFiscalDriver::class);
        $this->app->bind(ProviderAbsenceVerifier::class, UtcMicrosProviderAbsenceVerifier::class);
        $this->app->bind(CallbackPayloadArchive::class, VaulterCallbackPayloadArchiveAdapter::class);
        $this->app->bind(DocumentRenderer::class, TypstClosingDocumentRenderer::class);
        $this->app->bind(DocumentStorage::class, VaulterBillingDocumentStoreAdapter::class);
    }

    public function boot(QueueRegistry $queues): void
    {
        RelayBillableFeedJob::register($queues, $this->app);
        RunBilliumScheduleCycleJob::register($queues, $this->app);
    }
}
