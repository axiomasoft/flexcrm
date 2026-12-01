<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Tests\Security;

use FlexCrm\Modules\ExternalEgress\Domain\{LlmSseProxymaProhibition, ProviderRoutePolicy, WebhookDestinationPolicy};
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Proxyma\Configuration\ProxymaOptions;

final class ProxymaSsrfIpPinningAndGostMtlsTest extends TestCase
{
    #[DataProvider('prohibitedAddresses')]
    public function testUnsafeDnsAddressesAreRejected(string $address): void
    {
        $policy = new ProviderRoutePolicy([], new WebhookDestinationPolicy());
        $this->expectException(InvalidArgumentException::class);
        $policy->assertPublic($address);
    }

    public static function prohibitedAddresses(): array
    {
        return array_map(static fn (string $ip): array => [$ip], [
            '127.0.0.1', '10.0.0.1', '169.254.169.254', '100.64.0.1', '168.63.129.16',
            '::ffff:127.0.0.1', 'fc00::1', '64:ff9b::7f00:1',
        ]);
    }

    public function testAuthorityCannotBeSelectedByTheCaller(): void
    {
        $policy = new ProviderRoutePolicy(['sbis' => [
            'host' => 'online.sbis.ru', 'submit' => '/submit', 'status' => '/status',
        ]], new WebhookDestinationPolicy());
        self::assertSame('https://online.sbis.ru/status', $policy->url('sbis', 'https://online.sbis.ru:443', true));
        $this->expectException(InvalidArgumentException::class);
        $policy->url('sbis', 'socks5h://127.0.0.1:443');
    }

    public function testProxyMtlsUsesTheMountedSecretAndSseIsDenied(): void
    {
        $config = require dirname(__DIR__, 5).'/apps/ai/config/proxyma.php';
        $options = ProxymaOptions::fromArray($config);
        self::assertSame('/run/secrets/ai/gost-mtls/client.crt', $options->tls->proxyClientCerts['gost-egress-gateway.internal']['cert_path']);
        self::assertSame('/run/secrets/ai/gost-mtls/client.key', $options->tls->proxyClientCerts['gost-egress-gateway.internal']['key_path']);
        $defaults = $config['policy']['project_defaults'];
        LlmSseProxymaProhibition::assertEnabled($defaults);
        $defaults['llm_sse_streaming_allowed'] = true;
        $this->expectException(LogicException::class);
        LlmSseProxymaProhibition::assertEnabled($defaults);
    }
}
