<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Presentation\Console;

use FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium\BilliumInvoiceWorkflow;
use Illuminate\Console\Command;

final class BilliumInvoiceCommand extends Command
{
    protected $signature = 'billing:billium-invoice {step : issue, inspect or settle}
        {account} {invoice} {quoteHash?} {intent?}
        {--base-revision= : Current assignment revision for the locked quote}
        {--payment-operation= : Provider operation reference, required only for settle}';

    protected $description = 'Issue or inspect a Billium invoice, or settle a verified payment';

    public function handle(BilliumInvoiceWorkflow $workflow): int
    {
        $step = $this->argument('step');
        $payment = $this->option('payment-operation');
        $account = $this->argument('account');
        $invoice = $this->argument('invoice');
        $hash = $this->argument('quoteHash');
        $intent = $this->argument('intent');
        $revision = $this->option('base-revision');
        if (!is_string($account) || !is_string($invoice)) {
            return self::INVALID;
        }
        if ($step === 'inspect' && $hash === null && $intent === null && $payment === null && $revision === null) {
            $this->line(json_encode($workflow->inspect($account, $invoice), JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        if (!is_string($hash) || !is_string($intent)
            || ($revision !== null && !is_string($revision))) {
            return self::INVALID;
        }
        if ($step === 'issue' && $payment === null) {
            $workflow->issue($account, $invoice, $hash, $revision, $intent);
        } elseif ($step === 'settle' && is_string($payment) && trim($payment) !== '') {
            $workflow->settle($account, $invoice, $hash, $revision, $intent, $payment);
        } else {
            $this->error('Use issue without a payment operation or settle with --payment-operation.');

            return self::INVALID;
        }

        return self::SUCCESS;
    }
}
