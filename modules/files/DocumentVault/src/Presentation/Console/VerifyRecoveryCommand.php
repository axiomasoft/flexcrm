<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Console;

use FlexCrm\Modules\DocumentVault\Application\Recovery\Actions\VerifyRecoveryAction;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

final class VerifyRecoveryCommand extends Command
{
    protected $signature = 'files:verify-recovery {--manifest= : Trusted JSON hash and size inventory} {--root= : Restored plaintext verification root}';
    protected $description = 'Verify restored Vault content against a trusted inventory';

    public function handle(VerifyRecoveryAction $action): int
    {
        try {
            $manifestPath = $this->option('manifest');
            $root = realpath((string) $this->option('root'));
            if (!is_string($manifestPath) || $manifestPath === '' || $root === false || $root === '/' || !is_dir($root)) {
                throw new RuntimeException('Recovery requires --manifest and --root.');
            }
            $json = @file_get_contents($manifestPath);
            $manifest = $json === false ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($manifest)) {
                throw new RuntimeException('Invalid recovery manifest.');
            }
            $result = $action->verify($manifest, static function (string $key) use ($root) {
                if ($key === '' || str_starts_with($key, '/') || str_contains($key, "\0")) {
                    return false;
                }
                $path = realpath($root.'/'.$key);

                return $path !== false && str_starts_with($path, $root.'/') && is_file($path) ? @fopen($path, 'rb') : false;
            });
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));

            return $result['discrepancies'] === [] ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->error('Vault recovery verification failed.');

            return self::FAILURE;
        }
    }
}
