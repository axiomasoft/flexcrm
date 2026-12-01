<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Presentation\Console;

use FlexCrm\Modules\Feed\Infrastructure\SocKit\SocKitGate;
use Illuminate\Console\Command;

final class SocKitGateCheckCommand extends Command
{
    protected $signature = 'social:sockit:gate-check {--json}';

    public function handle(SocKitGate $gate): int
    {
        $report = $gate->inspect();
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line('Company feed driver '.$report['driver']);
            foreach ($report['gates'] as $name => $result) {
                $this->line($name.' '.$result['reason']);
            }
        }

        return self::SUCCESS;
    }
}
