<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\OutboundWebhookWorker;

Artisan::command('comms:webhooks:consume', function (OutboundWebhookWorker $worker): void {
    $worker->consume((string) gethostname());
});

app()->afterResolving(Schedule::class, static function (Schedule $schedule): void {
    if (getenv('FLEXCRM_NOTIFICATIONS_PROCESS') === 'worker') {
        $schedule->command('comms:webhooks:consume')->everySecond();
        $schedule->command('comms:webhooks:schedule')->everyTenSeconds();
    }
});

Artisan::command('comms:webhooks:schedule', function (
    \FlexCrm\Modules\Audit\Infrastructure\Security\AuditProcessScope $scopes,
    \FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories\PgWebhookDeliveryStore $store,
    \FlexChassis\Runtime\QueueRegistry $queue,
): void {
    $tenant = $scopes->resolve();
    foreach ($store->due($tenant) as $row) {
        if (!$store->reserveDispatch($scopes->resolve($row->company_id), $row->id)) {
            continue;
        }
        $receipt = $queue->dispatch(
            \FlexCrm\Modules\Audit\Infrastructure\Webhooks\OutboundWebhookOutboxConsumer::JOB,
            ['account_id' => $tenant->accountId, 'company_id' => $row->company_id, 'delivery_id' => $row->id],
            \FlexCrm\Modules\Audit\Application\Webhooks\Actions\DeliverOutboundWebhookJob::QUEUE,
        );
        if (!is_int($receipt) && !is_string($receipt)) {
            throw new \RuntimeException('Due webhook delivery was not queued.');
        }
    }
});
