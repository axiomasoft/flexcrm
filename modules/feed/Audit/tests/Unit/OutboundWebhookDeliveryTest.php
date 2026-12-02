<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode};
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Runtime\{ConnectionHygiene, FileSecrets, QueueRegistry};
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\{WireContext, WireHeaderConfig};
use FlexChassis\Wire\Testing\{ContractDouble, DoubleServer, FaultMode};
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\{WireOperation, WireProtocol, WireResult};
use FlexCrm\Modules\Audit\Application\Webhooks\Actions\DeliverOutboundWebhookJob;
use FlexCrm\Modules\Audit\Application\Webhooks\Ports\{WebhookDeliveryStore, WebhookFanoutStore, WebhookSecretCipher};
use FlexCrm\Modules\Audit\Application\Webhooks\Services\{WebhookDestination, WebhookSignature};
use FlexCrm\Modules\Audit\Application\Webhooks\WebhookProblem;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\{OutboundWebhookOutboxConsumer, WireProxymaWebhookDelivery};
use Illuminate\Database\DatabaseManager;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';

final class OutboundWebhookDeliveryTest extends TestCase
{
    private const string SUBSCRIPTION = '0194f3a3-0000-7000-8000-000000000311';
    private const string DELIVERY = '0194f3a3-0000-7000-8000-000000000401';
    private const string SECRET = 'whsec_test_flexcrm_2026_v1_0123456789abcdef';
    private const string BODY = '{"event_id":"0194f3a2-0000-7000-8000-000000000301","event_type":"crm.deal.won","data":{"deal_id":"0194f3a1-2000-7000-8000-000000000202","amount_minor":"1500000","currency":"RUB"}}';

    public function testByteExactSigningAndRotationOverlap(): void
    {
        $ts = 1795975200;
        $expected = 't=1795975200,v1=fd08652397120cad61ca5fd9b03ccadb5e6c03a6e1765efc1adb5eb717264a5f';
        self::assertSame($expected, WebhookSignature::sign($ts, self::DELIVERY, self::BODY, self::SECRET));
        $rotating = WebhookSignature::sign($ts, self::DELIVERY, self::BODY, self::SECRET, 'old');
        self::assertStringStartsWith($expected.',v1=', $rotating);
        self::assertTrue(WebhookSignature::verify($ts + 300, (string) $ts, self::DELIVERY, self::BODY, $rotating, 'old'));
        self::assertFalse(WebhookSignature::verify($ts + 301, (string) $ts, self::DELIVERY, self::BODY, $rotating, self::SECRET));
        self::assertFalse(WebhookSignature::verify($ts - 301, (string) $ts, self::DELIVERY, self::BODY, $rotating, self::SECRET));
        self::assertFalse(WebhookSignature::verify($ts, (string) $ts, self::DELIVERY, self::BODY."\n", $rotating, self::SECRET));
    }

    #[DataProvider('blockedDestinations')]
    public function testRejectsUnsafeDestinations(string $url): void
    {
        $this->expectException(WebhookProblem::class);
        WebhookDestination::requirePublicHttps($url);
    }

    public static function blockedDestinations(): iterable
    {
        foreach (['http://example.org/', 'https://127.0.0.1/', 'https://169.254.169.254/', 'https://[::1]/',
            'https://168.63.129.16/', 'https://[fc00::1]/', 'https://example.org@127.0.0.1/', 'https://2130706433/'] as $url) {
            yield [$url];
        }
    }

    public function testOutboxConsumerAcceptsEventsFromAllTenantCellsAndDropsWhispers(): void
    {
        $scope = new ScopeContext('flexcrm', F::ACCOUNT, F::INCARNATION, F::SCOPE, ScopeMode::Scoped, [F::SCOPE],
            F::ACTOR, F::ROLE, SchemaSearchPath::from(['feed', 'audit']));
        $staged = [];
        $fanout = $this->createMock(WebhookFanoutStore::class);
        $fanout->expects(self::exactly(5))->method('stage')->willReturnCallback(
            static function (ScopeContext $s, EventEnvelope $event) use (&$staged): array {
                $staged[] = $event->producerCell;

                return [];
            },
        );
        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $hygiene = new ConnectionHygiene($db);
        $queue = new QueueRegistry(new FileSecrets(sys_get_temp_dir()), $hygiene);
        $consumer = new OutboundWebhookOutboxConsumer($fanout, $queue, $hygiene, static fn (): ScopeContext => $scope);

        self::assertSame('audit.webhook_outbound', $consumer->consumerName());

        foreach (['crm', 'files', 'messenger', 'feed', 'ai'] as $cell) {
            $envelope = new EventEnvelope(
                self::DELIVERY, 'soc.post.published', 1, new DateTimeImmutable('2026-06-02T00:00:00Z'),
                $cell, 'intra_account', F::ACCOUNT, F::SCOPE, 'company', F::SCOPE,
                'system', null, null, 'post:'.self::DELIVERY, 1, 1, 'jcs-sha256-v1:'.str_repeat('0', 64),
                null, null, null, ['post_id' => self::DELIVERY],
            );
            $consumer->handle(new ConsumedDelivery(self::DELIVERY, '2026-06-02T00:00:00Z', self::DELIVERY,
                '2026-06-02T00:00:00Z', 'lease', 1, 1, 0, $envelope));
        }

        // Whisper payload must never fan out to outbound webhooks.
        $whisper = new EventEnvelope(
            self::DELIVERY, 'comms.message.posted', 1, new DateTimeImmutable('2026-06-02T00:00:00Z'),
            'messenger', 'intra_account', F::ACCOUNT, F::SCOPE, 'company', F::SCOPE,
            'human', F::ACTOR, F::ROLE, 'msg:'.self::DELIVERY, 1, 1, 'jcs-sha256-v1:'.str_repeat('0', 64),
            F::TRACE, null, null, ['message_kind' => 'internal_whisper'],
        );
        $consumer->handle(new ConsumedDelivery(self::DELIVERY, '2026-06-02T00:00:00Z', self::DELIVERY,
            '2026-06-02T00:00:00Z', 'lease', 1, 1, 0, $whisper));

        self::assertSame(['crm', 'files', 'messenger', 'feed', 'ai'], $staged);
    }

    public function testSignedWireDoubleAndTenAttemptRetryBudget(): void
    {
        $fixture = new F();
        $feedHeaders = new WireHeaderConfig('FlexCrm', 'feed', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig');
        $aiProtocol = new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'ai', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig'),
            $fixture,
            static fn (): int => F::NOW,
        );
        $feedProtocol = new WireProtocol($feedHeaders, $fixture, static fn (): int => F::NOW);
        $context = WireContext::fromClaims(
            array_replace(F::claims(), ['issuer_cell' => 'feed', 'audience_cell' => 'ai']),
            $feedHeaders,
        );
        $operation = new WireOperation(WireProxymaWebhookDelivery::OPERATION, 'POST', WireProxymaWebhookDelivery::PATH);
        $wirePath = is_file(dirname(__DIR__, 5).'/contracts/feed/wire.json')
            ? dirname(__DIR__, 5).'/contracts/feed/wire.json'
            : dirname(__DIR__, 5).'/contracts/comms/wire.json';
        $catalog = json_decode(file_get_contents($wirePath), flags: JSON_THROW_ON_ERROR);
        $contract = array_values(array_filter($catalog->operations, fn (object $op): bool => $op->name === $operation->name))[0];
        $validator = new Validator();
        $transport = new ContractDouble(new DoubleServer($aiProtocol, $operation,
            static function (WireCall $call) use ($contract, $validator): WireResult {
                self::assertTrue($validator->validate($call->payload(), $contract->request)->isValid());
                $headers = (array) $call->payload()->headers;
                self::assertSame(self::DELIVERY, $headers['X-FlexCrm-Delivery-Id']);
                self::assertSame(self::BODY, base64_decode($call->payload()->body_base64, true));
                self::assertTrue(WebhookSignature::verify(time(), $headers['X-FlexCrm-Webhook-Timestamp'], self::DELIVERY,
                    self::BODY, $headers['X-FlexCrm-Signature'], self::SECRET));
                $data = (object) ['http_status' => 204];
                self::assertTrue($validator->validate($data, $contract->responses->{'200'})->isValid());

                return WireResult::applied($data);
            },
        ), FaultMode::Unavailable);

        $states = [];
        $attempt = 0;
        $claimed = [
            'id' => self::DELIVERY, 'subscription_id' => self::SUBSCRIPTION, 'destination_url' => 'https://example.org/callback',
            'event_type' => 'comms.message.posted', 'outbox_event_id' => self::DELIVERY, 'traceparent' => F::TRACE,
            'raw_body' => self::BODY, 'payload_jcs_sha256' => hash('sha256', self::BODY), 'active_secret' => bin2hex(self::SECRET),
            'previous_secret' => null, 'started' => time(),
        ];
        $store = $this->createMock(WebhookDeliveryStore::class);
        $store->method('claim')->willReturnCallback(static function ($scope, $id, $token) use ($claimed, &$attempt): array {
            return $claimed + ['attempt_count' => ++$attempt, 'operation_id' => $token, 'attempt_headers' => null, 'recovering' => false];
        });
        $store->method('prepare')->willReturn(true);
        $store->expects($this->exactly(11))->method('settle')->willReturnCallback(
            static function ($scope, $id, $token, $result, $status, $delay) use (&$states): void {
                $states[] = [$status, $result->status, $delay];
            },
        );
        $cipher = $this->createStub(WebhookSecretCipher::class);
        $cipher->method('decrypt')->willReturn(self::SECRET);
        $tariffs = $this->createStub(TariffGatePort::class);
        $tariffs->method('hasFeature')->willReturn(true);
        $job = new DeliverOutboundWebhookJob($store, new WireProxymaWebhookDelivery(
            new WireClient($feedProtocol, $transport, static fn (): array => []), $context,
        ), $cipher, $tariffs);
        $scope = new ScopeContext('flexcrm', F::ACCOUNT, F::INCARNATION, F::SCOPE, ScopeMode::Scoped, [F::SCOPE],
            F::ACTOR, F::ROLE, SchemaSearchPath::from(['feed', 'audit']));

        for ($i = 0; $i < 10; ++$i) {
            $job->handle($scope, self::DELIVERY);
        }
        self::assertSame(array_fill(0, 9, 'retrying'), array_column(array_slice($states, 0, 9), 0));
        self::assertSame(['dead_lettered', 503, null], $states[9]);

        $transport->fault = null;
        $attempt = 0;
        $job->handle($scope, self::DELIVERY);
        self::assertSame(['succeeded', 204, null], $states[10]);
    }
}
