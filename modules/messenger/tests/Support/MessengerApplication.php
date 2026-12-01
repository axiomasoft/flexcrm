<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Support;

use Closure;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

final class MessengerApplication
{
    public static function boot(): Application
    {
        $path = dirname(__DIR__, 4).'/apps/messenger';
        $app = require $path.'/bootstrap/app.php';
        self::withoutGlobalHandlers($app->make(Kernel::class)->bootstrap(...));

        return $app;
    }

    /** @template T @param Closure(): T $work @return T */
    public static function withoutGlobalHandlers(Closure $work): mixed
    {
        $errorHandler = set_error_handler(static fn (): bool => false);
        restore_error_handler();
        $exceptionHandler = set_exception_handler(static function (): void {});
        restore_exception_handler();
        try {
            return $work();
        } finally {
            for ($index = 0; $index < 8; $index++) {
                $active = set_error_handler(static fn (): bool => false);
                restore_error_handler();
                if ($active === $errorHandler) {
                    break;
                }
                restore_error_handler();
            }

            for ($index = 0; $index < 8; $index++) {
                $active = set_exception_handler(static function (): void {});
                restore_exception_handler();
                if ($active === $exceptionHandler) {
                    break;
                }
                restore_exception_handler();
            }
        }
    }
}
