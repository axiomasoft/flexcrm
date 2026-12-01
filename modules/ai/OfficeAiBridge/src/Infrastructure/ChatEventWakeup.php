<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Infrastructure;

use Closure;
use FlexCrm\Modules\OfficeAiBridge\Application\ProjectOfficeStream;
use Illuminate\Contracts\Container\Container;
use Vaulter\Ai\Core\Workspace\ChatEventWakeup as VendorWakeup;

final readonly class ChatEventWakeup implements VendorWakeup
{
    public function __construct(private OfficeTransactions $transactions, private Container $container) {}

    public function notify(string $sessionId): void
    {
        $this->transactions->afterCommit($this->transactions->connection(), function () use ($sessionId): void {
            try {
                $this->container->make(ProjectOfficeStream::class)->project($sessionId);
            } catch (\Throwable) {
                logger()->warning('office_ai_stream_projection_failed');
            }
        });
    }

    public function subscribe(string $sessionId): Closure
    {
        return static fn (int $waitMs): bool => false;
    }
}
