<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Tests;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Modules\ExternalEgress\Contracts\WebhookEgress;
use FlexCrm\Modules\ExternalEgress\Infrastructure\Proxyma\WebhookProxymaWireEndpoint;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Proxyma\Application\Execution\WireSealer;
use Proxyma\Contracts\Execution\OutboundClient;
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Execution\AttemptResult;
use Proxyma\Domain\Execution\AuthorizedWireRequest;
use Proxyma\Domain\Execution\AuthorizedWireSnapshot;
use Proxyma\Domain\Execution\ExecutionContext;
use Proxyma\Domain\Execution\ExecutionSucceeded;
use Proxyma\Domain\Execution\OutboundRequest;
use Proxyma\Domain\Execution\RawResponseBody;
use Proxyma\Domain\Execution\ResolvedUrl;
use Proxyma\Domain\Execution\ResponseDescriptor;
use Proxyma\Domain\Execution\SealedWire;
use Proxyma\Domain\Execution\TlsTrustConfiguration;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Execution\WireRequest as ProxymaWireRequest;
use Proxyma\Domain\Health\HealthEpochMap;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Proxyma\Infrastructure\Http\PhysicalHttpTransport;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

#[Group('pg19')]
final class ProxymaBaseWebhookEgressEndpointTest extends ServiceComponentTestCase
{
    private const URL = 'https://webhook.example.test/receive';
    private const PIN = '93.184.215.14';
    private const TRACE = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
    private const RECEIPT_KEY = 'test-hmac-key-for-p71-receipts-only';
    private string $keyDirectory;
    private WireContext $context;

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->runtimeConnection();
        $binding = $db->selectOne(
            'SELECT incarnation, resource_ref, recovery_generation FROM public.tenant_binding WHERE singleton',
        );
        self::assertNotNull($binding);
        $keys = sys_get_temp_dir().'/p71-webhook-'.bin2hex(random_bytes(12));
        self::assertTrue(mkdir($keys, 0700));
        $this->keyDirectory = $keys;
        foreach (['feed' => random_bytes(32), 'messenger' => random_bytes(32), 'ai' => random_bytes(32), 'webhook-receipts' => self::RECEIPT_KEY] as $cell => $key) {
            $ring = json_encode(['active' => 'p71', 'keys' => ['p71' => base64_encode($key)]], JSON_THROW_ON_ERROR);
            self::assertSame(strlen($ring), file_put_contents($keys.'/'.$cell.'.json', $ring));
        }
        $account = (string) Str::uuid7();
        $prefix = 'proxyma.policy.project_defaults.';
        config([
            $prefix.'tenant_account_id' => $account,
            $prefix.'tenant_incarnation' => $binding->incarnation,
            $prefix.'tenant_resource_ref' => $binding->resource_ref,
            $prefix.'tenant_recovery_generation' => $binding->recovery_generation,
            $prefix.'wire_key_directory' => $keys,
            $prefix.'receipt_key_directory' => $keys,
        ]);
        $company = (string) Str::uuid7();
        $this->context = WireContext::fromClaims([
            'account_id' => $account, 'incarnation' => $binding->incarnation,
            'company_id' => $company, 'company_mode' => 'scoped',
            'actor_id' => (string) Str::uuid7(), 'active_role_id' => (string) Str::uuid7(),
            'active_role_slug' => 'company_owner', 'role_revision' => 1,
            'policy_epoch' => 1, 'access_epoch' => 1, 'org_epoch' => 1,
            'issuer_cell' => 'feed', 'audience_cell' => 'ai', 'issued_at_unix_ms' => time() * 1000,
            'nonce' => bin2hex(random_bytes(16)), 'hop_count' => 0,
        ], $this->sender('feed')->headers);
        $db->transaction(static function () use ($db, $account, $company): void {
            $db->selectOne(
                "SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_id', ?, true)",
                [$account, $company], false,
            );
            $db->table('ai_pxm.pxm_targets')->insert([
                'id' => (string) Str::uuid7(), 'tenant_key' => $account.':'.$company,
                'target_key' => 'webhook-test', 'canonical_origin' => 'https://webhook.example.test:443',
                'destination_policy_key' => 'default',
            ]);
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->keyDirectory)) {
            foreach (glob($this->keyDirectory.'/*.json') ?: [] as $path) {
                unlink($path);
            }
            rmdir($this->keyDirectory);
        }
        parent::tearDown();
    }

    public function test_signed_post_uses_dns_pin_and_replays_the_same_hmac_receipt_without_sending(): void
    {
        $payload = $this->payload(self::URL);
        $this->fakeOrigin($payload['headers'], 204);
        $key = (string) Str::uuid7();
        $first = $this->postWire($payload, $key)->result;
        self::assertSame(200, $first->status);
        self::assertFalse($first->replayed);
        $receipt = (array) $first->data;
        self::assertSame($payload['headers']['FlexCrm-Delivery-Id'], $receipt['delivery_id']);
        self::assertSame(204, $receipt['http_status']);
        self::assertSame(self::PIN, $receipt['pinned_ip']);
        self::assertFalse($receipt['replayed']);
        $hash = $receipt['receipt_sha256'];
        unset($receipt['receipt_sha256'], $receipt['replayed']);
        $canonical = (new JcsCanonicalizer())->canonicalize(json_encode($receipt, JSON_THROW_ON_ERROR), true);
        self::assertSame(hash_hmac('sha256', $canonical, self::RECEIPT_KEY), $hash);

        $second = $this->postWire($payload, $key)->result;
        self::assertSame(200, $second->status);
        self::assertTrue($second->replayed);
        self::assertEquals($receipt + ['receipt_sha256' => $hash, 'replayed' => true], (array) $second->data);

        $stored = $this->runtimeConnection()->transaction(function () use ($key): ?object {
            $db = $this->runtimeConnection();
            $db->selectOne(
                "SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_id', ?, true)",
                [$this->context->accountId, $this->context->scopeId], false,
            );

            return $db->table('ai_pxm.webhook_delivery_receipts')
                ->where('tenant_key', $this->context->accountId.':'.$this->context->scopeId)
                ->where('idempotency_key', $key)
                ->first();
        });
        self::assertNotNull($stored);
        self::assertSame($payload['headers']['FlexCrm-Delivery-Id'], $stored->delivery_id);
        self::assertSame(64, strlen((string) $stored->request_digest));
        $storedReceipt = json_decode((string) $stored->receipt, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($hash, $storedReceipt['receipt_sha256']);
        self::assertSame(self::PIN, $storedReceipt['pinned_ip']);
    }

    public function test_signed_post_rejects_replayed_wire_nonce(): void
    {
        $payload = $this->payload(self::URL);
        $this->fakeOrigin($payload['headers'], 204);
        $operation = new WireOperation(WebhookProxymaWireEndpoint::OPERATION, 'POST', WebhookProxymaWireEndpoint::PATH);
        $sender = $this->sender('feed');
        $signed = $sender->request(
            $operation,
            $this->context,
            (string) Str::uuid7(),
            (string) Str::uuid7(),
            json_encode($payload, JSON_THROW_ON_ERROR),
            10_000,
            self::TRACE,
        );

        $firstResp = $this->call($signed->method, $signed->path,
            server: $this->transformHeadersToServerVars($signed->headers), content: $signed->body);
        $first = $sender->verifyResponse($signed, 'ai', new WireResponse(
            $firstResp->getStatusCode(), $firstResp->headers->all(), $firstResp->getContent(),
        ))->result;
        self::assertSame(200, $first->status);

        // Replaying the exact same signed Wire request reuses the Wire nonce and must fail closed with 409.
        $replayResp = $this->call($signed->method, $signed->path,
            server: $this->transformHeadersToServerVars($signed->headers), content: $signed->body);
        $replay = $sender->verifyResponse($signed, 'ai', new WireResponse(
            $replayResp->getStatusCode(), $replayResp->headers->all(), $replayResp->getContent(),
        ))->result;
        self::assertSame(409, $replay->status);
        self::assertSame('wire_replay_detected', $replay->problem->error_code);
    }

    public function test_signed_post_requires_feed_and_a_scoped_company_in_the_deployed_tenant(): void
    {
        $egress = $this->createMock(WebhookEgress::class);
        $egress->expects(self::never())->method('deliver');
        $this->app->instance(WebhookEgress::class, $egress);
        foreach ([
            ['issuer_cell' => 'messenger'],
            ['company_mode' => 'system'],
            ['company_mode' => 'holding_all'],
            ['account_id' => (string) Str::uuid7()],
            ['incarnation' => $this->context->incarnation.'-other'],
        ] as $claims) {
            $receipt = $this->postWire($this->payload(self::URL), (string) Str::uuid7(), $claims);
            self::assertSame(403, $receipt->result->status);
            self::assertSame('forbidden_issuer', $receipt->result->problem->error_code);
        }
    }

    public function test_signed_post_rejects_a_redirect_and_keeps_that_result_on_replay(): void
    {
        $payload = $this->payload(self::URL);
        $this->fakeOrigin($payload['headers'], 302, ['location' => ['https://127.0.0.1/redirect-target']]);
        $key = (string) Str::uuid7();
        foreach ([$this->postWire($payload, $key), $this->postWire($payload, $key)] as $receipt) {
            self::assertSame(422, $receipt->result->status);
            self::assertSame('destination_forbidden', $receipt->result->problem->error_code);
        }
    }

    public function test_signed_post_rejects_a_private_selected_pin_before_physical_send(): void
    {
        $this->fakeOrigin([], 204, pin: '10.0.0.1');
        $receipt = $this->postWire($this->payload(self::URL), (string) Str::uuid7());
        self::assertSame(422, $receipt->result->status);
        self::assertSame('destination_forbidden', $receipt->result->problem->error_code);
    }

    public function test_signed_post_rejects_non_tls_and_private_urls_before_proxyma(): void
    {
        $outbound = $this->createMock(OutboundClient::class);
        $outbound->expects(self::never())->method('execute');
        $this->app->instance(OutboundClient::class, $outbound);
        foreach (['http://webhook.example.test', 'https://127.0.0.1', 'https://10.0.0.1',
            'https://169.254.169.254', 'https://[::ffff:127.0.0.1]', 'socks5h://webhook.example.test'] as $url) {
            $result = $this->postWire($this->payload($url), (string) Str::uuid7())->result;
            self::assertSame(422, $result->status, $url);
            self::assertSame('destination_forbidden', $result->problem->error_code, $url);
        }
    }

    private function fakeOrigin(array $sentHeaders, int $status, array $responseHeaders = [], string $pin = self::PIN): void
    {
        $scope = $this->app->make(ConnectionScope::class);
        $curl = new PhysicalHttpTransport($scope, new WireSealer($scope, str_repeat('w', 32)));
        $origin = $this->createMock(PhysicalTransport::class);
        if ($pin !== self::PIN) {
            $origin->expects(self::never())->method('sendOnce');
        } else {
            $origin->expects(self::once())->method('sendOnce')->willReturnCallback(
                function (AuthorizedWireRequest $request) use ($curl, $sentHeaders, $status, $responseHeaders): AttemptResult {
                    self::assertSame(self::PIN, $this->app->make('request')->attributes->get('proxyma.webhook.pinned_ip'));
                    self::assertSame(0, $this->runtimeConnection()->transactionLevel());
                    $options = (new ReflectionMethod($curl, 'options'))->invoke($curl, $request->prepared);
                    self::assertSame(['webhook.example.test:443:'.self::PIN], $options[CURLOPT_RESOLVE]);
                    self::assertSame(['webhook.example.test:443:'.self::PIN.':443'], $options[CURLOPT_CONNECT_TO]);
                    self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
                    self::assertSame(0, $options[CURLOPT_MAXREDIRS]);
                    self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
                    self::assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
                    foreach (['FlexCrm-Delivery-Id', 'FlexCrm-Webhook-Timestamp', 'FlexCrm-Signature'] as $header) {
                        self::assertContains(strtolower($header).': '.$sentHeaders[$header], $options[CURLOPT_HTTPHEADER]);
                    }
                    return AttemptResult::delivered(new ResponseDescriptor($status, $responseHeaders, new RawResponseBody(''), 0, 0));
                },
            );
        }
        $this->app->instance(PhysicalHttpTransport::class, $origin);
        // Resolve before any HTTP request so the test exercises a cached transport.
        $physical = $this->app->make(PhysicalTransport::class);
        $outbound = $this->createMock(OutboundClient::class);
        $outbound->expects(self::once())->method('execute')->willReturnCallback(
            function (OutboundRequest $out, ExecutionContext $context) use ($physical, $pin): ExecutionSucceeded {
                $request = $this->preparedRequest($out, $context, $pin);
                $result = $physical->sendOnce($request);
                return new ExecutionSucceeded($result->response, [$request->wire->physicalAttemptId]);
            },
        );
        $this->app->instance(OutboundClient::class, $outbound);
    }

    private function preparedRequest(OutboundRequest $out, ExecutionContext $context, string $address): AuthorizedWireRequest
    {
        $call = $context->operation;
        $wire = new ProxymaWireRequest($out->operationId, new Uuid((string) Str::uuid7()), $out->targetId,
            1, $out->method, $out->url, $out->timeouts, $call->deadlineAt, $out->headers, $out->body, $out->idempotency);
        $egress = new EgressIdentity('webhook-egress');
        $route = new Route(new Uuid((string) Str::uuid7()), $call->owner->tenantKey, 'webhook-route', RouteKind::Direct, null, true, $egress);
        $snapshot = new AuthorizedWireSnapshot(new Uuid((string) Str::uuid7()), $route->id, $route->kind,
            null, 1, new ResolvedUrl($out->url, self::PIN), $egress, $out->url->origin, 'default', new HealthEpochMap([]),
            $call->owner, $wire->fingerprint(), (int) hrtime(true) + 1_000_000_000);
        $sealed = new SealedWire($wire, $route, new ResolvedUrl($out->url, $address), new TlsTrustConfiguration());
        // Proxyma mints this capability in its own DB pipeline. The fixture only exercises the host transport.
        $fixture = (new ReflectionClass(AuthorizedWireRequest::class))->newInstanceWithoutConstructor();
        foreach (['wire' => $wire, 'snapshot' => $snapshot, 'prepared' => $sealed] as $member => $value) {
            new ReflectionProperty(AuthorizedWireRequest::class, $member)->setValue($fixture, $value);
        }
        return $fixture;
    }

    private function sender(string $issuer): WireProtocol
    {
        $headers = new WireHeaderConfig('FlexCrm', $issuer, ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central',
            signatureSuffix: 'Context-Sig', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode');
        return new WireProtocol($headers, new MountedWireKeys(new FileSecrets($this->keyDirectory)));
    }

    private function postWire(array $payload, string $key, array $claimOverrides = []): WireReceipt
    {
        $operation = new WireOperation(WebhookProxymaWireEndpoint::OPERATION, 'POST', WebhookProxymaWireEndpoint::PATH);
        $sender = $this->sender($claimOverrides['issuer_cell'] ?? 'feed');
        $context = WireContext::fromClaims(array_replace(
            $this->context->claims(),
            ['nonce' => bin2hex(random_bytes(16))],
            $claimOverrides,
        ), $sender->headers);
        $request = $sender->request($operation, $context, (string) Str::uuid7(), $key,
            json_encode($payload, JSON_THROW_ON_ERROR), 10_000, self::TRACE);
        $response = $this->call($request->method, $request->path,
            server: $this->transformHeadersToServerVars($request->headers), content: $request->body);
        return $sender->verifyResponse($request, 'ai', new WireResponse(
            $response->getStatusCode(), $response->headers->all(), $response->getContent(),
        ));
    }

    private function payload(string $url): array
    {
        $timestamp = (string) time();
        return [
            'subscription_id' => (string) Str::uuid7(), 'target_url' => $url, 'body_base64' => base64_encode('{}'),
            'headers' => [
                'FlexCrm-Delivery-Id' => (string) Str::uuid7(), 'FlexCrm-Webhook-Timestamp' => $timestamp,
                'FlexCrm-Signature' => 't='.$timestamp.',v1='.str_repeat('a', 64),
                'FlexCrm-Event-Type' => 'test.event', 'FlexCrm-Event-Id' => (string) Str::uuid7(), 'traceparent' => self::TRACE,
            ],
        ];
    }
}
