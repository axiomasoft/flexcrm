<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Tests;

use FlexCrm\Modules\ExternalEgress\Domain\WebhookDestinationPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProxymaBaseWebhookEgressAndSsrfTest extends TestCase
{
    #[DataProvider('forbiddenUrls')]
    public function test_denies_non_tls_and_nonpublic_destinations(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new WebhookDestinationPolicy())->host($url);
    }

    public static function forbiddenUrls(): iterable
    {
        foreach ([
            'http://example.com', 'https://127.0.0.1', 'https://10.0.0.1', 'https://169.254.169.254',
            'https://168.63.129.16', 'https://100.64.0.1', 'https://[fc00::1]', 'https://[::ffff:127.0.0.1]',
            'https://[64:ff9b::a00:1]', 'socks5h://example.com', 'https://example.com:8443',
        ] as $url) {
            yield $url => [$url];
        }
    }

    public function test_a_prohibited_dns_answer_blocks_an_otherwise_allowed_https_destination(): void
    {
        $policy = new WebhookDestinationPolicy();
        self::assertSame('example.com', $policy->host('https://example.com/path'));
        $policy->assertPublic('1.1.1.1');
        $this->expectException(InvalidArgumentException::class);
        $policy->assertPublic('192.168.10.1');
    }
}
