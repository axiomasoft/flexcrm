<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories\Omnichannel;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\OmnichannelIngressQueue;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Cache\Repository;
use Throwable;

final readonly class QueuedOmnichannelIngress implements OmnichannelIngressQueue
{
    public const string TYPE = 'comms.omnichannel.webhook';

    public function __construct(private QueueRegistry $queue, private Factory $cache, private ConnectionHygiene $hygiene) {}

    public function enqueue(string $provider, string $bindingKey, string $deliveryId, string $body): void
    {
        $this->hygiene->assertIdle();
        $scope = 'omni:in:'.$provider.':'.$bindingKey;
        $event = $scope.':'.hash('sha256', $deliveryId);
        $cache = $this->cache->store('central');
        if (!$cache instanceof Repository || !(($store = $cache->getStore()) instanceof LockProvider) || config('queue.default') !== 'database') {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.omnichannel_ingress_unavailable', 'Omnichannel ingress is unavailable.', legacyCode: 'omnichannel_ingress_unavailable');
        }
        try {
            $lock = $store->lock($event.':enqueue', 5);
            if (!$lock->get()) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.omnichannel_ingress_unavailable', 'Omnichannel ingress is unavailable.', legacyCode: 'omnichannel_ingress_unavailable');
            }
            try {
                if ($cache->get($event) !== true) {
                    $bucket = $scope.':'.intdiv(time(), 60);
                    $cache->add($bucket, 0, 120);
                    $attempts = $cache->increment($bucket);
                    if (!is_int($attempts) || $attempts < 1) {
                        throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.omnichannel_ingress_unavailable', 'Omnichannel ingress is unavailable.', legacyCode: 'omnichannel_ingress_unavailable');
                    }
                    if ($attempts > 600) {
                        throw new DomainProblem(ProblemCategory::RateLimited, 'messenger.webhook_rate_limited', 'Omnichannel webhook rate limit exceeded.', legacyCode: 'webhook_rate_limited');
                    }
                    $receipt = $this->queue->dispatch(self::TYPE, [
                        'provider' => $provider, 'binding_key' => $bindingKey,
                        'delivery_id' => $deliveryId, 'body_base64' => base64_encode($body),
                    ], 'comms:comms-omnichannel');
                    if (!is_int($receipt) && !is_string($receipt)) {
                        throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.omnichannel_ingress_unavailable', 'Omnichannel ingress is unavailable.', legacyCode: 'omnichannel_ingress_unavailable');
                    }
                    $cache->put($event, true, 86400);
                }
            } finally {
                $lock->release();
            }
        } catch (DomainProblem $problem) {
            throw $problem;
        } catch (Throwable) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.omnichannel_ingress_unavailable', 'Omnichannel ingress is unavailable.', legacyCode: 'omnichannel_ingress_unavailable');
        }
    }
}
