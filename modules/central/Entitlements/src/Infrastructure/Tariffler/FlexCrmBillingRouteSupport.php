<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Tariffler;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use Illuminate\Contracts\Config\Repository;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Data\BillingRouteProof;

final readonly class FlexCrmBillingRouteSupport implements BillingRouteSupport
{
    public function __construct(private Repository $config) {}

    public function qualify(Ref $basis, string $meter, string $unit, Ref $priceRef): ?BillingRouteProof
    {
        if ($meter === '' || $unit === '') {
            return null;
        }

        $routes = $this->config->get('tariffler.billing_routes', []);
        if (!is_array($routes)) {
            return null;
        }
        $selector = [self::ref($basis), $meter, $unit, self::ref($priceRef)];
        $matches = [];
        foreach ($routes as $route) {
            if (is_array($route) && ($route['selector'] ?? null) === $selector) {
                $matches[] = $route;
            }
        }
        if (count($matches) !== 1) {
            return null;
        }

        $route = $matches[0];
        ZeroFloatAssertion::assertNoFloatsRecursive($route);
        $version = $route['version'] ?? null;
        $mapping = $route['commercial_mapping'] ?? null;
        $until = $route['valid_until'] ?? null;
        if (!is_string($version) || $version === '' || !is_array($mapping)
            || !is_string($mapping['mappingRef'] ?? null) || $mapping['mappingRef'] === '' || !is_string($until)
            || array_key_exists('subjectRef', $mapping)) {
            return null;
        }

        $expiry = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $until, new DateTimeZone('UTC'));
        if ($expiry === false || $expiry->format('Y-m-d\TH:i:s\Z') !== $until || $expiry <= new DateTimeImmutable()) {
            return null;
        }

        return new BillingRouteProof($version, $expiry, $mapping);
    }

    /** @return array{string, string, string} */
    private static function ref(Ref $ref): array
    {
        return [$ref->namespace, $ref->type, $ref->externalId];
    }
}
