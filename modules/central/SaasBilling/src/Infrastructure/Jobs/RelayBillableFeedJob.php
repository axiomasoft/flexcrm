<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Jobs;

use Billium\Core\Contracts\Runtime\CallerContext;
use FlexChassis\Runtime\ProgressHeartbeat;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\SaasBilling\Application\RelayBillableFeedHandler;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

final readonly class RelayBillableFeedJob
{
    public const string TYPE = 'billing.relay-billable-feed';

    public function __construct(
        private RelayBillableFeedHandler $relay,
        private CallerContext $callers,
        private ProgressHeartbeat $heartbeat,
    ) {}

    public static function register(QueueRegistry $registry, Container $container): void
    {
        // QueueRegistry verifies HMAC; QueueContextBoundary checks connection hygiene before resolving the job.
        $registry->register(self::TYPE, static fn (array $payload): bool => $container->make(self::class)->handle($payload));
    }

    public static function dispatch(QueueRegistry $registry, CallerContext $callers, string $spaceId, string $windowId): mixed
    {
        $caller = $callers->current();

        return $registry->dispatch(self::TYPE, [
            'space_id' => $spaceId, 'window_id' => $windowId, 'installation_ref' => $caller->installationRef,
            'seller_ref' => $caller->sellerRef, 'environment' => $caller->environment,
        ]);
    }

    /** @param array<string, bool|int|string|null> $payload */
    public function handle(array $payload): bool
    {
        $space = $payload['space_id'] ?? null;
        $window = $payload['window_id'] ?? null;
        $caller = $this->callers->current();
        if (count($payload) !== 5 || !is_string($space) || !is_string($window)
            || ($payload['installation_ref'] ?? null) !== $caller->installationRef
            || ($payload['seller_ref'] ?? null) !== $caller->sellerRef || ($payload['environment'] ?? null) !== $caller->environment) {
            throw new InvalidArgumentException('The relay job differs from the authenticated billing scope.');
        }
        $closed = $this->relay->handle($space, $window);
        $this->heartbeat->mark('queue');

        return $closed;
    }
}
