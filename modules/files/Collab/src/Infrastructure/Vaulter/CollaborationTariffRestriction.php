<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Vaulter;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;

final readonly class CollaborationTariffRestriction
{
    public const string FEATURE = 'vaulter.collab';

    public function __construct(private Container $container) {}

    public function requireFeature(string $accountId): void
    {
        $allowed = $this->container->bound(TariffGatePort::class)
            ? $this->container->make(TariffGatePort::class)->hasFeature($accountId, self::FEATURE)
            : ($this->container->make(CollaborationTariffPolicy::class)->current($accountId)['allowed'] ?? false);
        if (!$allowed) {
            throw new HttpResponseException(new JsonResponse(['code' => 'tariff_feature_disabled'], 403));
        }
    }
}
