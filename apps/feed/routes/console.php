<?php

declare(strict_types=1);

use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexCrm\Modules\Audit\Application\Webhooks\Actions\DeliverOutboundWebhookJob;
use FlexCrm\Modules\Audit\Infrastructure\Erasure\ErasureWorker;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories\PgWebhookDeliveryStore;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\{OutboundWebhookOutboxConsumer, OutboundWebhookWorker};
use FlexCrm\Modules\Audit\Presentation\Console\AuditMaintenanceCommands;
use FlexCrm\Modules\Feed\Infrastructure\Outbox\SckOutboxRelay;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;

require_once __DIR__.'/../app/Console/Kernel.php';

AuditMaintenanceCommands::register();
app()->afterResolving(Schedule::class, AuditMaintenanceCommands::schedule(...));
// Foundation's console kernel schedule() is empty; schedule:run only sees events added here.
app()->afterResolving(Schedule::class, static function (Schedule $schedule): void {
    \App\Console\Kernel::registerSchedule($schedule, app());
});

app()->afterResolving(Schedule::class, static function (Schedule $schedule): void {
    if (getenv('AUDIT_PROCESS') === 'worker' || getenv('FEED_PROCESS') === 'worker') {
        $schedule->command('audit:erasure:receipts')->everySecond();
        $schedule->command('audit:erasure:advance')->everySecond();
        $schedule->command('audit:webhooks:consume')->everySecond();
        $schedule->command('audit:webhooks:schedule')->everyTenSeconds();
        $schedule->command('feed:sck-outbox:relay')->everySecond();
    }
});

Artisan::command('audit:erasure:receipts', function (ErasureWorker $worker): void {
    $worker->consumeReceipts((string) gethostname());
});

Artisan::command('audit:erasure:advance', function (
    CellProcessScope $scopes,
    ErasureWorker $worker,
): void {
    $worker->handle($scopes->resolve());
});

Artisan::command('audit:webhooks:consume', function (OutboundWebhookWorker $worker): void {
    $worker->consume((string) gethostname());
});

Artisan::command('audit:webhooks:schedule', function (
    CellProcessScope $scopes,
    PgWebhookDeliveryStore $store,
    QueueRegistry $queue,
): void {
    $tenant = $scopes->resolve();
    foreach ($store->due($tenant) as $row) {
        if (!$store->reserveDispatch($scopes->resolve($row->company_id), $row->id)) {
            continue;
        }
        $receipt = $queue->dispatch(
            OutboundWebhookOutboxConsumer::JOB,
            ['account_id' => $tenant->accountId, 'company_id' => $row->company_id, 'delivery_id' => $row->id],
            DeliverOutboundWebhookJob::QUEUE,
        );
        if (!is_int($receipt) && !is_string($receipt)) {
            throw new \RuntimeException('Due webhook delivery was not queued.');
        }
    }
});

Artisan::command('feed:sck-outbox:relay', function (
    CellProcessScope $scopes,
    SckOutboxRelay $relay,
): void {
    $tenant = $scopes->resolve();
    if ($tenant->scopeId !== null) {
        $relay->relayBatch($tenant);
    }
});
