<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Console;

use FlexCrm\Modules\Audit\Application\Actions\ObserveAuditOutboxLoadAction;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditProcessScope;
use Illuminate\Console\Command;
use RuntimeException;

final class ObserveAuditTransportCommand extends Command
{
    protected $signature = 'audit:transport:observe {eps}';

    public function handle(AuditProcessScope $context, ObserveAuditOutboxLoadAction $observe): int
    {
        $eps = filter_var($this->argument('eps'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($eps === false) {
            throw new RuntimeException('Provide the measured per-account events per second.');
        }
        $this->info($observe->handle($context->resolve(), $eps) ? 'JetStream threshold reached.' : 'PostgreSQL transport active.');

        return self::SUCCESS;
    }
}
