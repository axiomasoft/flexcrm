<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Infrastructure;

use Closure;
use Commerz\Ports\Assets\Contracts\AssetResolverPort;
use Commerz\Ports\Assets\Data\AssetRef;
use Commerz\Ports\Assets\Data\ResolvedAsset;
use DateTimeImmutable;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;

final readonly class CommerzAssetResolverAdapter implements AssetResolverPort
{
    /** @param (Closure(): ?WireContext)|null $context */
    public function __construct(
        private WireClient $wire,
        private ?WireOperation $operation = null,
        private ?Closure $context = null,
    ) {}

    public function resolve(AssetRef $asset, ?string $variant = null): ?ResolvedAsset
    {
        return $this->resolveMany([$asset], $variant)[(string) $asset] ?? null;
    }

    public function resolveMany(array $assets, ?string $variant = null): array
    {
        $urls = $this->urls($assets, $variant, null);
        $resolved = [];
        foreach ($assets as $asset) {
            $url = $urls[(string) $asset] ?? null;
            if ($url !== null) {
                $resolved[(string) $asset] = new ResolvedAsset($asset, $url);
            }
        }

        return $resolved;
    }

    public function signedUrl(AssetRef $asset, DateTimeImmutable $expiresAt, ?string $variant = null): ?string
    {
        return $this->urls([$asset], $variant, $expiresAt)[(string) $asset] ?? null;
    }

    private function urls(array $assets, ?string $variant, ?DateTimeImmutable $expiresAt): array
    {
        if ($this->operation === null || $this->operation->mutation || $this->context === null
            || ($expiresAt !== null && $expiresAt <= new DateTimeImmutable())) {
            return [];
        }
        $refs = array_values(array_unique(array_map(
            static fn (AssetRef $asset): string => (string) $asset,
            array_filter($assets, static fn (AssetRef $asset): bool => $asset->type === 'vaulter'),
        )));
        if ($refs === []) {
            return [];
        }
        $this->wire->refuseInsideTransaction();
        $context = ($this->context)();
        if ($context === null || $context->issuerCell !== 'crm' || $context->audienceCell !== 'files') {
            return [];
        }
        $result = $this->wire->call(
            $this->operation,
            $context,
            UuidV7::generate(),
            null,
            json_encode(['refs' => $refs, 'variant' => $variant, 'expires_at' => $expiresAt?->format(DATE_ATOM)], JSON_THROW_ON_ERROR),
        )->result;
        if ($result->outcome !== WireOutcome::Applied || !($result->data->urls ?? null) instanceof \stdClass) {
            return [];
        }
        $urls = get_object_vars($result->data->urls);

        return array_filter(array_intersect_key($urls, array_fill_keys($refs, true)), static fn (mixed $url): bool =>
            is_string($url) && strlen($url) <= 2048 && filter_var($url, FILTER_VALIDATE_URL) !== false && str_starts_with($url, 'https://'));
    }
}
