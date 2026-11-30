<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Console;

use FlexCrm\Modules\DocumentVault\Infrastructure\Storage\S3ConditionalPutProbe;
use Illuminate\Console\Command;
use Throwable;

final class S3ConditionalPutSelfTestCommand extends Command
{
    protected $signature = 'files:s3:self-test-conditional-put {--json}';
    protected $description = 'Verify that the Vault bucket rejects a second conditional PUT with HTTP 412';

    public function handle(): int
    {
        try {
            $this->laravel->make(S3ConditionalPutProbe::class)->verify();
        } catch (Throwable) {
            $this->line($this->option('json') ? '{"conditional_put_412":false}' : 'Vault S3 conditional PUT check failed.');

            return self::FAILURE;
        }
        $this->line($this->option('json') ? '{"conditional_put_412":true}' : 'Vault S3 rejected the second conditional PUT with HTTP 412.');

        return self::SUCCESS;
    }
}
