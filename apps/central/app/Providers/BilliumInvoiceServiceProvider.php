<?php

declare(strict_types=1);

namespace FlexCrm\Central\Providers;

use Billium\Laravel\Wire\SignedTransport;
use Flex\Kernel\Database\StateMachineSqlGuard;
use Flex\Kernel\Json\JcsCanonicalizer;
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
use FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium\SignedInvoiceLedger;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class BilliumInvoiceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(BilliumInvoiceWorkflow::class, static function (Application $app): BilliumInvoiceWorkflow {
            $config = $app['config']->get('billium_ledger');
            $config['environment'] = $app['config']->get('saas_billing.environment');
            foreach (['origin', 'tenant', 'installation_ref', 'seller_ref', 'environment', 'accounts_file', 'client_kid',
                'client_seed_file', 'server_kid', 'server_key_hex'] as $name) {
                if (!is_string($config[$name] ?? null) || trim($config[$name]) === '') {
                    throw new RuntimeException("Missing Billium ledger configuration: {$name}.");
                }
            }
            $raw = (new JcsCanonicalizer())->canonicalize(self::readFile($config['accounts_file']), true);
            $accounts = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($accounts) || array_is_list($accounts)) {
                throw new RuntimeException('Invalid Billium account bindings.');
            }
            $transport = new SignedTransport(
                $app->make(Factory::class), $config['origin'], $config['client_kid'],
                trim(self::readFile($config['client_seed_file'])), $config['server_kid'], $config['server_key_hex'], $config,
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
                $db, $invoices, $quotes, $calculator, $orchestrator, new SignedInvoiceLedger($transport, $db),
                ['sellerRef' => $config['seller_ref'], 'installationRef' => $config['installation_ref'], 'environment' => $config['environment']],
                $config['tenant'], $accounts,
            );
        });
    }

    private static function readFile(string $file): string
    {
        if (!str_starts_with($file, '/') || !is_file($file) || !is_readable($file) || ($bytes = file_get_contents($file)) === false) {
            throw new RuntimeException('Billium requires a readable local configuration file.');
        }

        return $bytes;
    }
}
