<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use Illuminate\Contracts\Cache\Factory as CacheFactory;

/**
 * Signs and publishes Ed25519 tenant route descriptors (`tenant-route:v1:<account_id>`)
 * into Redis DB 1 (`central` store) for `TenantBindingAdapter` and CRM SPA/Wire admission.
 */
final readonly class TenantRoutePublisher
{
    private const string DOMAIN = "tenant-route-descriptor/v1\0";

    public function __construct(
        private CacheFactory $cache,
        private ?string $keysDirectory = null,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    /**
     * @param array{
     *     account_id: string,
     *     cluster_id: string,
     *     database_name: string,
     *     incarnation: string,
     *     route_revision: string,
     *     recovery_generation: string,
     *     host: string,
     *     port: int,
     *     slug?: string,
     *     display_name?: string,
     *     subdomain_host?: string
     * } $route
     */
    public function publish(array $route, int $ttlSeconds = 3600): void
    {
        $dir = $this->keysDirectory ?? (getenv('TENANT_ROUTE_ED25519_KEYS_DIR') ?: '/run/secrets/central/tenant-route-ed25519');
        $secrets = new FileSecrets($dir);
        ['kid' => $keyId, 'key' => $seed] = $secrets->key('signing.json', SODIUM_CRYPTO_SIGN_SEEDBYTES, maximumBytes: SODIUM_CRYPTO_SIGN_SEEDBYTES);

        $pair = null;
        try {
            $pair = sodium_crypto_sign_seed_keypair($seed);
            $secret = sodium_crypto_sign_secretkey($pair);
        } finally {
            sodium_memzero($seed);
            if (is_string($pair)) {
                sodium_memzero($pair);
            }
        }

        $now = time();
        $resourceRef = 'account:'.$route['account_id'];
        $signed = [
            'resource_ref' => $resourceRef,
            'incarnation' => $route['incarnation'],
            'route_revision' => (string) $route['route_revision'],
            'recovery_generation' => $route['recovery_generation'],
            'cluster_id' => $route['cluster_id'],
            'host' => $route['host'],
            'port' => (int) $route['port'],
            'database' => $route['database_name'],
            'key_id' => $keyId,
            'expires_at' => $now + $ttlSeconds,
        ];

        $canonical = $this->jcs->canonicalize(json_encode($signed, JSON_THROW_ON_ERROR), zeroFloat: true);
        try {
            $sigBytes = sodium_crypto_sign_detached(self::DOMAIN.$canonical, $secret);
        } finally {
            sodium_memzero($secret);
        }

        $signed['signature'] = sodium_bin2base64($sigBytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);

        $record = [
            'state' => 'active',
            'resource_ref' => $resourceRef,
            'incarnation' => $route['incarnation'],
            'route_revision' => (string) $route['route_revision'],
            'recovery_generation' => $route['recovery_generation'],
            'account_slug' => $route['slug'] ?? '',
            'account_name' => $route['display_name'] ?? ($route['slug'] ?? ''),
            'subdomain_host' => $route['subdomain_host'] ?? '',
            'signed_route' => $signed,
        ];

        $store = $this->cache->store('central');
        $store->put('tenant-route:v1:'.$route['account_id'], $record, $ttlSeconds);

        $host = strtolower(trim((string) ($route['subdomain_host'] ?? '')));
        if ($host !== '') {
            $store->put('tenant-domain:v1:'.$host, $route['account_id'], $ttlSeconds);
        }
    }
}
