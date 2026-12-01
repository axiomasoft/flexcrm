<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Jobs;

use Billium\Core\Contracts\Runtime\CallerContext;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Runtime\ProgressHeartbeat;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\SaasBilling\Application\ManageBilliumScheduleHandler;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

final readonly class RunBilliumScheduleCycleJob
{
    public const string TYPE = 'billing.run-schedule-cycle';

    public function __construct(
        private ManageBilliumScheduleHandler $schedules,
        private CallerContext $callers,
        private ProgressHeartbeat $heartbeat,
    ) {}

    public static function register(QueueRegistry $registry, Container $container): void
    {
        $registry->register(self::TYPE, static fn (array $payload): int => $container->make(self::class)->handle($payload));
    }

    public static function dispatch(QueueRegistry $registry, CallerContext $callers, DateTimeImmutable $asOf): mixed
    {
        $caller = $callers->current();

        return $registry->dispatch(self::TYPE, [
            'installation_ref' => $caller->installationRef, 'seller_ref' => $caller->sellerRef,
            'environment' => $caller->environment, 'as_of' => $asOf->getTimestamp(),
        ]);
    }

    /** @param array<string, bool|int|string|null> $payload */
    public function handle(array $payload): int
    {
        $caller = $this->callers->current();
        $asOf = $payload['as_of'] ?? null;
        if (count($payload) !== 4 || !is_int($asOf)
            || ($payload['installation_ref'] ?? null) !== $caller->installationRef
            || ($payload['seller_ref'] ?? null) !== $caller->sellerRef || ($payload['environment'] ?? null) !== $caller->environment) {
            throw new InvalidArgumentException('The schedule job differs from the authenticated billing scope.');
        }
        $count = $this->schedules->runCycle((new DateTimeImmutable('@'.$asOf))->setTimezone(new DateTimeZone('UTC')));
        $this->heartbeat->mark('queue');

        return $count;
    }
}
