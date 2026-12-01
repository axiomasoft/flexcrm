<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Console;

use FlexCrm\Modules\Audit\Application\Actions\ObserveAuditOutboxLoadAction;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditProcessScope;
use Illuminate\Console\Command;

final class ObserveAuditTransportCommand extends Command
{
    protected $signature = 'audit:transport:observe';

    public function handle(AuditProcessScope $context, ObserveAuditOutboxLoadAction $observe): int
    {
        $this->info($observe->handle($context->resolve()) ? 'JetStream threshold reached.' : 'PostgreSQL transport active.');

        return self::SUCCESS;
    }
}
