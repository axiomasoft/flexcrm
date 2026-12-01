<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Pipeline;

use Brick\Math\BigInteger;
use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;
use Throwable;

final readonly class ValidateTariffEntitlementStage
{
    public const string MESSENGER = 'comms.messenger.enabled';
    public const string VOICE = 'comms.voice_messages.enabled';
    public const string WEBHOOKS = 'comms.webhooks.enabled';

    public function __construct(private ?TariffGatePort $gate = null) {}

    public function exemptsSuperAdmin(): bool
    {
        return false;
    }

    public function requireFeature(string $accountId, string $feature): void
    {
        try {
            $enabled = $this->gate?->hasFeature($accountId, $feature) === true;
        } catch (Throwable) {
            throw new MessengerProblem(503, 'tariff_entitlements_unavailable');
        }

        if (!$enabled) {
            throw new MessengerProblem(403, 'tariff_feature_disabled');
        }
    }

    public function requireCapacity(string $accountId, string $metric, int $requested, int $ceiling): void
    {
        try {
            if ($this->gate === null) {
                throw new \RuntimeException('Tariff authority is unavailable.');
            }
            $limit = $this->gate->limitFor($accountId, $metric);
            $planAllows = $limit === null || BigInteger::of($limit)->isGreaterThanOrEqualTo($requested);
        } catch (Throwable) {
            throw new MessengerProblem(503, 'tariff_entitlements_unavailable');
        }
        if (!$planAllows || $requested > $ceiling) {
            throw new MessengerProblem(402, 'quota_exceeded');
        }
    }
}
