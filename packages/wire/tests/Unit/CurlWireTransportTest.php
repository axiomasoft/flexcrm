<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Unit;

use CurlHandle;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireTransportException;
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use PHPUnit\Framework\TestCase;

final class CurlWireTransportTest extends TestCase
{
    public function testTransportConfiguresTheHandleBeforeDelegatingToHostCurl(): void
    {
        $f = new F();
        $url = 'https://app-b.internal'.F::operation()->path;
        $executions = 0;
        $transport = new CurlWireTransport(
            [F::TARGET_CELL => 'https://app-b.internal'],
            curl_init(...),
            static function (CurlHandle $handle) use ($url, &$executions): false {
                ++$executions;
                self::assertSame($url, curl_getinfo($handle, CURLINFO_EFFECTIVE_URL));

                return false;
            },
        );
        try {
            $transport->send($f->request(), F::TARGET_CELL, 151);
            self::fail('Transport accepted a failed cURL transfer.');
        } catch (WireTransportException $error) {
            self::assertSame('wire_unavailable', $error->errorCode);
            self::assertSame(1, $executions);
        }
    }
}
