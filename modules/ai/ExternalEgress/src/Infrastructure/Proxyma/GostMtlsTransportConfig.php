<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Infrastructure\Proxyma;

use DateTimeImmutable;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\ExternalEgress\Domain\{ProviderRoutePolicy, UnknownReconcileGuard};
use Proxyma\Application\Execution\{DestinationPolicy, ProxyResolver, WireSealer};
use Proxyma\Contracts\Security\TlsTrustPolicy;
use Proxyma\Domain\Catalog\{CanonicalOrigin, EgressIdentity, Endpoint, ProxyProtocol, Route, RouteKind, Target};
use Proxyma\Domain\Execution\{Duration, ExecutionContext, IdempotencyClass, OperationCorrelation, OwnerRef, PreparedHeaders,
    RequestTimeoutPolicy, SafeUrl, SealedWire, Uuid, WireBody, WireRequest};
use Proxyma\Domain\Policy\{SubjectChain, SubjectRef};
use LogicException;
use RuntimeException;
use stdClass;

final readonly class GostMtlsTransportConfig
{
    public const HOST = 'gost-egress-gateway.internal';

    public function __construct(private ProviderRoutePolicy $policy, private DestinationPolicy $destinations,
        private ProxyResolver $proxies, private TlsTrustPolicy $tls, private WireSealer $sealer) {}

    public function prepare(stdClass $row, OwnerRef $owner, int $deadlineNs, int $timeout, ?string $body): SealedWire
    {
        $readOnly = $body === null;
        $url = $this->policy->url($row->route_key, $row->canonical_origin, $readOnly);
        if ($readOnly) {
            $url .= '?operation_id='.rawurlencode($row->operation_id);
        }
        $url = new SafeUrl($url);
        $tenant = $owner->tenantKey;
        $target = new Target(new Uuid($row->target_id), $tenant, $row->route_key,
            CanonicalOrigin::fromUrl($url->reveal()), 'construction', (int) $row->target_revision);
        $endpoint = new Endpoint(new Uuid($row->endpoint_id), $tenant, ProxyProtocol::Https, self::HOST,
            443, revision: (int) $row->endpoint_revision);
        $route = new Route(new Uuid($row->route_id), $tenant, $row->route_key, RouteKind::Proxy,
            $endpoint->id, true, EgressIdentity::explicit('construction_gost'), revision: (int) $row->route_revision,
            endpointRevision: $endpoint->revision);
        $operation = new Uuid($row->operation_id);
        $deadline = (new DateTimeImmutable())->modify('+'.$timeout.' milliseconds');
        $context = new ExecutionContext(new OperationCorrelation($operation, $owner, $deadline, $owner->token()),
            new SubjectChain(new SubjectRef($tenant, 'construction_submission', $owner->ownerId)),
            new Duration($timeout), $deadlineNs);
        $destination = $this->destinations->resolve($url, $context, min(1000, $timeout), $target);
        foreach ($destination->addresses as $address) {
            $this->policy->assertPublic($address);
        }
        $proxy = $this->proxies->resolve($endpoint, min(1000, $timeout));
        $originTls = $this->tls->tlsConfigurationFor($target->origin, $target->id);
        $proxyTls = $this->tls->proxyConfigurationFor(self::HOST);
        if ($originTls->caBundleSha256 === null || $proxyTls->caBundleSha256 === null
            || $proxyTls->clientCertSha256 === null || $proxyTls->clientKeySha256 === null) {
            throw new RuntimeException('Construction requires pinned trust bundles and proxy mTLS.');
        }
        $timeout = min($timeout, intdiv($deadlineNs - hrtime(true), 1_000_000) - 400);
        if ($timeout < 1) {
            throw WireDeadlineBudget::exceeded();
        }
        $request = new WireRequest($operation, new Uuid($row->physical_attempt_id), $target->id, 1,
            $readOnly ? 'GET' : 'POST', $url, new RequestTimeoutPolicy(min(1000, $timeout), $timeout, $timeout, cleanupMarginMs: 50),
            $deadline, new PreparedHeaders($readOnly ? ['Accept' => 'application/json'] : [
                'Content-Type' => 'application/json', 'Idempotency-Key' => $owner->token(), 'X-Operation-Id' => $row->operation_id,
            ]), $readOnly ? null : WireBody::fromString($body),
            $readOnly ? IdempotencyClass::ReadOnly : IdempotencyClass::AmbiguousWrite);
        return $this->sealer->seal($request, $route, $destination, $originTls, proxyTls: $proxyTls, proxy: $proxy);
    }

    public function lookup(SealedWire $wire, int $timeout): string
    {
        $proxy = $wire->proxy ?? throw new LogicException('Pinned proxy is required.');
        $tls = $wire->proxyTls ?? throw new LogicException('Proxy mTLS is required.');
        $host = $wire->destination->originalHost;
        $ip = static fn (string $address): string => str_contains($address, ':') ? '['.$address.']' : $address;
        $body = '';
        $curl = curl_init($wire->request->url->reveal());
        if ($curl === false || !curl_setopt_array($curl, [
            CURLOPT_HTTPGET => true, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0, CURLOPT_NETRC => CURL_NETRC_IGNORED, CURLOPT_SUPPRESS_CONNECT_HEADERS => true,
            CURLOPT_NOSIGNAL => true, CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CAINFO => $wire->tls->caBundlePath, CURLOPT_PROXY => 'https://'.self::HOST.':443',
            CURLOPT_NOPROXY => '', CURLOPT_HTTPPROXYTUNNEL => true, CURLOPT_PROXY_SSL_VERIFYPEER => true,
            CURLOPT_PROXY_SSL_VERIFYHOST => 2, CURLOPT_PROXY_CAINFO => $tls->caBundlePath,
            CURLOPT_PROXY_SSLCERT => $tls->clientCertPath, CURLOPT_PROXY_SSLKEY => $tls->clientKeyPath,
            CURLOPT_CONNECT_TO => [$host.':443:'.$ip($wire->destination->address).':443'],
            CURLOPT_RESOLVE => [$host.':443:'.$ip($wire->destination->address), self::HOST.':443:'.$ip($proxy->address)],
            CURLOPT_TIMEOUT_MS => $timeout, CURLOPT_CONNECTTIMEOUT_MS => min(1000, $timeout),
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 16384) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]) || curl_exec($curl) === false || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            return UnknownReconcileGuard::UNKNOWN;
        }
        $result = json_decode($body, true);
        return is_array($result) && ($result['operation_id'] ?? null) === $wire->request->operationId->value
            && is_string($result['status'] ?? null) ? UnknownReconcileGuard::fromProviderStatus($result['status'])
            : UnknownReconcileGuard::UNKNOWN;
    }
}
