<?php

declare(strict_types=1);

namespace FlexCrm\Central\Providers;

use Flex\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\AiMetering\Application\Services\ControLlmMeteringService;
use FlexCrm\Modules\AiMetering\Infrastructure\ControLLM\FlexCrmControLlmAdapter;
use FlexCrm\Modules\Billing\Application\Services\BillingOrchestrationService;
use FlexCrm\Modules\Billing\Application\Services\HamiltonTariffPriceCalculator;
use FlexCrm\Modules\Billing\Application\Services\MultiSellerOrderSplitterService;
use FlexCrm\Modules\Billing\Domain\Events\SubledgerJournalReadyV1;
use FlexCrm\Modules\Billing\Infrastructure\Outbox\SubledgerJournalWriter;
use FlexCrm\Modules\Billing\Infrastructure\Persistence\PgInvoiceRepository;
use FlexCrm\Modules\Billing\Infrastructure\Persistence\PgPricingQuoteRepository;
use FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium\BilliumInvoiceWorkflow;
use FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium\BilliumLedgerConnection;
use FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium\SignedInvoiceLedger;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\ServiceProvider;

final class BilliumInvoiceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(BilliumInvoiceWorkflow::class, static function (Application $app): BilliumInvoiceWorkflow {
            $ledger = new BilliumLedgerConnection(
                $app->make(Factory::class), $app['config']->get('billium_ledger'), $app['config']->get('saas_billing.environment'),
            );
            $db = $app['db']->connection('control_plane');
            $invoices = new PgInvoiceRepository($db, $app->make(StateMachineSqlGuard::class));
            $quotes = new PgPricingQuoteRepository($db, $app->make(StateMachineSqlGuard::class));
            $calculator = new HamiltonTariffPriceCalculator($quotes, $invoices);
            $writer = new SubledgerJournalWriter($db);
            $metering = new ControLlmMeteringService(new FlexCrmControLlmAdapter($db));
            $orchestrator = new BillingOrchestrationService(
                $calculator, new MultiSellerOrderSplitterService(), $invoices,
                recordSubledgerJournal: static function (SubledgerJournalReadyV1 $event) use ($writer): void {
                    $writer->record($event);
                },
                aiCreditsPackGranter: static function (string $account, int $quantity, string $operation, string $invoice) use ($metering): void {
                    $balance = $metering->grantPackCredits($account, $quantity, $operation, $invoice);
                    unset($balance);
                },
            );

            return new BilliumInvoiceWorkflow(
                $db, $invoices, $quotes, $calculator, $orchestrator, new SignedInvoiceLedger($ledger->transport, $db),
                $ledger->scope, $ledger->tenant, $ledger->accounts,
            );
        });
    }
}
