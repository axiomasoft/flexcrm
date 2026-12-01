<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Console;

use FlexCrm\Modules\Audit\Infrastructure\Security\AuditProcessScope;
use FlexCrm\Modules\Audit\Infrastructure\Transport\AuditOutboxWorker;
use Illuminate\Console\Command;

final class ConsumeAuditOutboxCommand extends Command
{
    protected $signature = 'audit:outbox:consume {--worker=}';

    public function handle(AuditProcessScope $context, AuditOutboxWorker $consume): int
    {
        $worker = $this->option('worker') ?? gethostname();
        $count = $consume->handle($context->resolve(), (string) $worker);
        $this->info("Acknowledged {$count} audit deliveries.");

        return self::SUCCESS;
    }
}
