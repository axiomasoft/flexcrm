<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Unit;

use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireRequest;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CurlWireTransportVerbAndSignalTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function bodylessInputs(): iterable
    {
        yield 'GET with empty string' => ['GET', ''];
        yield 'GET with empty object' => ['GET', '{}'];
        yield 'HEAD with empty string' => ['HEAD', ''];
        yield 'HEAD with empty object' => ['HEAD', '{}'];
    }

    #[DataProvider('bodylessInputs')]
    public function testBodylessProtocolRequestOmitsContentTypeSignsEmptyObjectDigestAndVerifies(
        string $method,
        string $payload,
    ): void {
        $f = new F();
        $sender = $f->protocol(F::CALLER_CELL);
        $receiver = $f->protocol(F::TARGET_CELL);
        $op = new WireOperation('records.snapshot.read', $method, '/internal/v1/records/snapshot', mutation: false);

        $request = $sender->request($op, $f->context(), F::OPERATION_ID, null, $payload, 500, F::TRACE);

        self::assertSame('', $request->body);
        self::assertNull($request->header('Content-Type'));
        self::assertSame(JcsDigest::ofCanonical('{}')->value, $request->header('AppWire-Content-Digest'));

        $call = $receiver->verifyRequest($request, $op);
        self::assertSame(JcsDigest::ofCanonical('{}')->value, $call->inputHash->value);
        self::assertEquals((object) [], $call->payload());
    }

    public function testBodylessProtocolRejectsNonEmptyPayloadOnClientAndServer(): void
    {
        $f = new F();
        $sender = $f->protocol(F::CALLER_CELL);
        $receiver = $f->protocol(F::TARGET_CELL);
        $op = new WireOperation('records.snapshot.read', 'GET', '/internal/v1/records/snapshot', mutation: false);

        try {
            $sender->request($op, $f->context(), F::OPERATION_ID, null, '{"filter":1}', 500, F::TRACE);
            self::fail('Expected InvalidArgumentException for non-empty GET payload.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('GET/HEAD', $e->getMessage());
        }

        $valid = $sender->request($op, $f->context(), F::OPERATION_ID, null, '', 500, F::TRACE);
        $withBody = new WireRequest('GET', $valid->path, $valid->headers, '{}');
        try {
            $receiver->verifyRequest($withBody, $op);
            self::fail('Expected invalid_json WireError for GET request carrying HTTP body.');
        } catch (WireError $e) {
            self::assertSame('invalid_json', $e->errorCode);
            self::assertSame(400, $e->status);
        }
    }

    #[DataProvider('nonEmptyBodylessMethods')]
    public function testCurlWireTransportRejectsNonEmptyBodyOnGetAndHead(string $method): void
    {
        $opened = false;
        $transport = new CurlWireTransport(
            [F::TARGET_CELL => 'http://127.0.0.1:8080'],
            static function () use (&$opened) {
                $opened = true;

                return curl_init();
            },
            curl_exec(...),
        );

        $this->expectException(LogicException::class);
        try {
            $transport->send(new WireRequest($method, '/internal/v1/test', [], '{}'), F::TARGET_CELL, 250);
        } finally {
            self::assertFalse($opened);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function nonEmptyBodylessMethods(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'HEAD' => ['HEAD'];
        yield 'lowercase get' => ['get'];
    }

    public function testCurlWireTransportSendsBodylessGetWithoutPostfieldsUnderSubSecondTimeout(): void
    {
        $source = file_get_contents(__DIR__.'/../../src/Client/CurlWireTransport.php');
        self::assertIsString($source);
        self::assertStringContainsString('CURLOPT_NOSIGNAL => true', $source);
        self::assertStringContainsString('CURLOPT_HTTPGET', $source);
        self::assertStringContainsString('CURLOPT_NOBODY', $source);

        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($server, 'Failed to open local loopback socket: '.$errstr);

        try {
            $address = stream_socket_get_name($server, false);
            self::assertIsString($address);
            stream_set_blocking($server, false);

            $capturedRawRequest = '';
            $transport = new CurlWireTransport(
                [F::TARGET_CELL => 'http://'.$address],
                curl_init(...),
                static function (\CurlHandle $ch) use ($server, &$capturedRawRequest): string|bool {
                    $mh = curl_multi_init();
                    curl_multi_add_handle($mh, $ch);
                    $clientConn = null;
                    $responded = false;
                    $deadline = hrtime(true) + 2_000_000_000;

                    do {
                        $status = curl_multi_exec($mh, $active);
                        if ($clientConn === null) {
                            $accepted = @stream_socket_accept($server, 0);
                            if (is_resource($accepted)) {
                                $clientConn = $accepted;
                                stream_set_blocking($clientConn, false);
                            }
                        }
                        if (is_resource($clientConn)) {
                            $chunk = fread($clientConn, 8192);
                            if (is_string($chunk) && $chunk !== '') {
                                $capturedRawRequest .= $chunk;
                            }
                            if (!$responded && str_contains($capturedRawRequest, "\r\n\r\n")) {
                                fwrite($clientConn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}");
                                fclose($clientConn);
                                $clientConn = null;
                                $responded = true;
                            }
                        }
                        if ($active > 0) {
                            usleep(1000);
                        }
                    } while ($active > 0 && $status === CURLM_OK && hrtime(true) < $deadline);

                    $content = curl_multi_getcontent($ch);
                    curl_multi_remove_handle($mh, $ch);
                    curl_multi_close($mh);

                    return is_string($content) ? $content : false;
                },
            );

            $f = new F();
            $op = new WireOperation('records.snapshot.read', 'GET', '/internal/v1/records/snapshot', mutation: false);
            $getReq = $f->protocol(F::CALLER_CELL)->request($op, $f->context(), F::OPERATION_ID, null, '', 300, F::TRACE);

            // Sub-second timeoutMs = 250 exercises CURLOPT_NOSIGNAL => true + CURLOPT_HTTPGET.
            $response = $transport->send($getReq, F::TARGET_CELL, 250);

            self::assertSame(200, $response->status);
            self::assertSame('{}', $response->body);
            self::assertStringStartsWith("GET /internal/v1/records/snapshot HTTP/1.1\r\n", $capturedRawRequest);
            self::assertStringNotContainsStringIgnoringCase('Content-Length:', $capturedRawRequest);
            self::assertStringNotContainsStringIgnoringCase('Content-Type:', $capturedRawRequest);
            self::assertTrue(str_ends_with($capturedRawRequest, "\r\n\r\n"));
        } finally {
            fclose($server);
        }
    }
}
