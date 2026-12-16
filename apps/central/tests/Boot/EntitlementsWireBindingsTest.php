<?php

declare(strict_types=1);

namespace FlexCrm\Tests\ControlPlane;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Billing\Application\Actions\CreateAmendmentDraftAction;
use FlexCrm\Modules\Billing\Application\Queries\CalculateQuoteQuery;
use FlexCrm\Modules\Entitlements\Infrastructure\Wire\EntitlementsWireEndpoint;
use FlexCrm\Modules\Organization\Application\Ports\ProfileLookup;
use FlexCrm\Modules\Organization\Contracts\VerticalSlotReader;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\PhpRedisConnection;
use PHPUnit\Framework\TestCase;
use Redis;
use ReflectionClass;

final class EntitlementsWireBindingsTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../../..';

    public function test_pricing_and_draft_resolve_without_opening_a_database_connection(): void
    {
        $central = $this->boot('central');
        $connections = $central['db']->getConnections();

        self::assertInstanceOf(CalculateQuoteQuery::class, $central->make(CalculateQuoteQuery::class));
        self::assertInstanceOf(CreateAmendmentDraftAction::class, $central->make(CreateAmendmentDraftAction::class));
        self::assertSame($connections, $central['db']->getConnections());
    }

    public function test_both_hosts_use_the_published_profile_and_central_signs_a_replayed_get_rejection(): void
    {
        $directory = sys_get_temp_dir().'/entitlement-wire-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        try {
            foreach (['crm', 'central'] as $cell) {
                file_put_contents($directory.'/'.$cell.'.json', json_encode([
                    'active' => 'current', 'keys' => ['current' => base64_encode(random_bytes(32))],
                ], JSON_THROW_ON_ERROR));
            }
            $crm = $this->boot('crm');
            $crm['config']->set('org_structure.wire_key_directory', $directory);
            $client = $crm->make(WireProtocol::class);
            self::assertInstanceOf(ProfileLookup::class, $crm->make(ProfileLookup::class));
            self::assertInstanceOf(VerticalSlotReader::class, $crm->make(VerticalSlotReader::class));

            $central = $this->boot('central');
            $central['config']->set('auth_idp.wire_key_directory', $directory);
            $redis = $this->createMock(Redis::class);
            $claimed = [];
            $redis->expects(self::exactly(2))->method('set')->willReturnCallback(
                static function (string $key, string $value, array $options) use (&$claimed): bool {
                    self::assertMatchesRegularExpression('/^wire:nonce:v1:central:crm:[a-f0-9]{32}$/', $key);
                    self::assertSame(['NX', 'PX' => 65000], $options);
                    $fresh = !isset($claimed[$key]);
                    $claimed[$key] = $value;

                    return $fresh;
                },
            );
            $redis->method('getLastError')->willReturn(null);
            $connections = 0;
            $available = true;
            $factory = $this->createStub(Factory::class);
            $factory->method('connection')->willReturnCallback(
                static function (string $name) use ($redis, &$connections, &$available): PhpRedisConnection {
                    self::assertSame('central', $name);
                    ++$connections;
                    if (!$available) {
                        throw new \RedisException('Test Redis unavailable');
                    }

                    return new PhpRedisConnection($redis);
                },
            );
            $central->instance('redis', $factory);
            $server = $central->make(WireProtocol::class);
            $endpoint = $central->make(EntitlementsWireEndpoint::class);
            self::assertSame(0, $connections);
            $schema = json_decode(file_get_contents(self::ROOT.'/contracts/_shared/wire-envelope.schema.json'), true, flags: JSON_THROW_ON_ERROR);
            $cells = $schema['$defs']['CellName']['enum'];
            foreach (['crm' => $client, 'central' => $server] as $cell => $protocol) {
                self::assertSame($cells, $protocol->headers->cells);
                self::assertSame($cell, $protocol->headers->localCell);
                self::assertSame('central', $protocol->headers->controlPlaneCell);
                self::assertSame('FlexCrm-Context-Sig', $protocol->headers->signature());
            }
            $claims = array_replace($schema['examples'][0]['context'], ['issuer_cell' => 'crm', 'audience_cell' => 'central']);
            $context = WireContext::fromClaims($claims, $client->headers, accountLevel: true);
            $operation = new WireOperation('cp.entitlements.get_signed_snapshot', 'GET',
                EntitlementsWireEndpoint::PREFIX.$context->accountId.'/snapshot', mutation: false, accountLevel: true);
            $request = $client->request($operation, $context, UuidV7::generate(), null, '', 1000, $schema['examples'][0]['traceparent']);
            self::assertSame('', $request->body);
            self::assertNull($request->header('Content-Type'));
            $call = $server->verifyRequest($request, $operation);
            self::assertSame($claims['policy_epoch'], $call->context->policyEpoch);
            self::assertSame($claims['company_id'], $call->context->scopeId);

            $http = Request::create($request->path, $request->method);
            $http->headers->replace($request->headers);
            $send = static function () use ($endpoint, $http, $client, $request): WireResult {
                $reply = $endpoint->handle($http);

                return $client->verifyResponse($request, 'central', new WireResponse(
                    $reply->getStatusCode(), $reply->headers->all(), $reply->getContent(),
                ))->result;
            };
            $replay = $send();
            self::assertSame(409, $replay->status);
            self::assertSame(WireOutcome::NotApplied, $replay->outcome);
            self::assertSame('replay_detected', $replay->problem->error_code);
            self::assertFalse($replay->problem->retryable);

            $available = false;
            $outage = $send();
            self::assertSame(503, $outage->status);
            self::assertSame(WireOutcome::NotApplied, $outage->outcome);
            self::assertSame('replay_guard_unavailable', $outage->problem->error_code);
            self::assertTrue($outage->problem->retryable);
        } finally {
            foreach (glob($directory.'/*.json') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    public function test_only_declared_snapshot_consumers_can_read(): void
    {
        $manifest = json_decode(file_get_contents(self::ROOT.'/architecture/manifests/cells.json'), true, flags: JSON_THROW_ON_ERROR);
        $consumers = [];
        foreach ($manifest['cells'] as $cell) {
            $service = json_decode(file_get_contents(self::ROOT.'/'.$cell['app_path'].'/service.json'), true, flags: JSON_THROW_ON_ERROR);
            if (in_array('cp.entitlements.get_signed_snapshot', $service['consumes']['http'], true)) {
                $consumers[] = $cell['id'];
            }
        }
        self::assertEqualsCanonicalizing($consumers, (new ReflectionClass(EntitlementsWireEndpoint::class))->getConstant('READ_CALLERS'));
    }

    private function boot(string $cell): Application
    {
        $app = require self::ROOT.'/apps/'.$cell.'/bootstrap/app.php';
        try {
            $app->make(Kernel::class)->bootstrap();
        } finally {
            restore_error_handler();
            restore_exception_handler();
        }

        return $app;
    }
}
