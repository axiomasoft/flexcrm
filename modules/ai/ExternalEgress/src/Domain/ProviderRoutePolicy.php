<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Domain;

use InvalidArgumentException;

final readonly class ProviderRoutePolicy
{
    public const PROVIDERS = ['gge_ecpe', 'diadoc', 'sbis', 'eis_44fz'];

    public function __construct(private array $routes, private WebhookDestinationPolicy $destinations) {}

    public function url(string $provider, string $origin, bool $readOnly = false): string
    {
        $route = $this->routes[$provider] ?? [];
        $host = $route['host'] ?? '';
        $path = $route[$readOnly ? 'status' : 'submit'] ?? null;
        if (!in_array($provider, self::PROVIDERS, true) || $origin !== 'https://'.$host.':443'
            || !is_string($path) || preg_match('#\A/(?!/)[A-Za-z0-9/_~.%:-]*\z#D', $path) !== 1
            || preg_match('~(?:\A|/)(?:\.|%2e){1,2}(?:/|\z)~iD', $path) === 1
            || preg_match('~%(?:2f|5c|25|00|0[ad])~i', $path) === 1) {
            throw new InvalidArgumentException('Construction route is unavailable.');
        }
        $url = 'https://'.$host.$path;
        $this->destinations->host($url);
        return $url;
    }

    public function assertPublic(string $address): void
    {
        $this->destinations->assertPublic($address);
    }
}
