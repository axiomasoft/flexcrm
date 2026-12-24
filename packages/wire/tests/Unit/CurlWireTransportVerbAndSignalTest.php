<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Unit;

use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Server\WireKernel;
use FlexChassis\Wire\Signing\WireSignatureVerifier;
use FlexChassis\Wire\Tests\Support\ScriptedConnection;
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\SQLiteConnection;
use InvalidArgumentException;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CurlWireTransportVerbAndSignalTest extends TestCase
{
    public function testRejectsOversizedProofEvenWhenTheTransportIgnoresTheDeclaredSize(): void
    {
        $transport = new CurlWireTransport(
            ['authority' => 'https://authority.example'],
            execute: static fn (): string => str_repeat('x', 4097),
            maxResponseBytes: 4096,
        );
        $this->expectException(\FlexChassis\Wire\Client\WireTransportException::class);
        $transport->send(new WireRequest('POST', '/admit', [], '{}'), 'authority', 200);
    }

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

        $f = new F();
        $op = new WireOperation('records.snapshot.read', 'GET', '/internal/v1/records/snapshot', mutation: false);
        $getReq = $f->protocol(F::CALLER_CELL)->request($op, $f->context(), F::OPERATION_ID, null, '', 300, F::TRACE);

        // Sub-second timeoutMs = 250 exercises CURLOPT_NOSIGNAL => true + CURLOPT_HTTPGET.
        [$response, $capturedRawRequest] = $this->sendViaLoopbackSocket(
            $getReq,
            "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}",
            250,
        );

        self::assertSame(200, $response->status);
        self::assertSame('{}', $response->body);
        self::assertStringStartsWith("GET /internal/v1/records/snapshot HTTP/1.1\r\n", $capturedRawRequest);
        self::assertStringNotContainsStringIgnoringCase('Content-Length:', $capturedRawRequest);
        self::assertStringNotContainsStringIgnoringCase('Content-Type:', $capturedRawRequest);
        self::assertTrue(str_ends_with($capturedRawRequest, "\r\n\r\n"));
    }

    public function testHeadEmptyResponsesAuthenticateAcrossKernelAndCurlTransportWithoutDegradingTo502(): void
    {
        $f = new F();
        $db = $this->createStub(ConnectionInterface::class);
        new ScriptedConnection($db);
        $authz = $this->createStub(AuthorizerInterface::class);
        $authz->method('authorize')->willReturn(new AuthzSnapshot(42, 3, 17, 5));
        $fence = $this->createStub(EpochFenceReaderInterface::class);

        $receiver = $f->protocol(F::TARGET_CELL);
        $sender = $f->protocol(F::CALLER_CELL);
        $kernel = new WireKernel(
            $receiver,
            $db,
            new WireCommandStore('integration', 'test_wire_commands', false),
            $authz,
            $fence,
            F::scope(...),
        );

        $headOp = new WireOperation('records.snapshot.head', 'HEAD', '/internal/v1/records/snapshot', mutation: false);
        $headReq = $sender->request($headOp, $f->context(), F::OPERATION_ID, null, '', 500, F::TRACE);

        // 1. Signed 200 HEAD response has empty body and authenticates as Applied.
        $headRes = $kernel->handle($headReq, $headOp, static fn (): WireResult => WireResult::applied());
        self::assertSame(200, $headRes->status);
        self::assertSame('', $headRes->body);
        $headReceipt = $sender->verifyResponse($headReq, F::TARGET_CELL, $headRes);
        self::assertSame(200, $headReceipt->result->status);
        self::assertSame(WireOutcome::Applied, $headReceipt->result->outcome);

        // 2. Real CurlWireTransport HEAD (CURLOPT_NOBODY) over loopback authenticates cleanly.
        $headReq2 = $sender->request($headOp, $f->context(), F::OPERATION_ID, null, '', 300, F::TRACE);
        $serverRes2 = $kernel->handle($headReq2, $headOp, static fn (): WireResult => WireResult::applied());
        $rawHeaders = "HTTP/1.1 200 OK\r\n";
        foreach ($serverRes2->headers as $name => $val) {
            $rawHeaders .= $name.': '.$val."\r\n";
        }
        $rawHeaders .= "Content-Length: 0\r\nConnection: close\r\n\r\n";

        [$curlRes, $capturedRawRequest] = $this->sendViaLoopbackSocket($headReq2, $rawHeaders, 250);
        self::assertSame(200, $curlRes->status);
        self::assertSame('', $curlRes->body);
        self::assertStringStartsWith("HEAD /internal/v1/records/snapshot HTTP/1.1\r\n", $capturedRawRequest);
        $curlReceipt = $sender->verifyResponse($headReq2, F::TARGET_CELL, $curlRes);
        self::assertSame(200, $curlReceipt->result->status);
        self::assertSame(WireOutcome::Applied, $curlReceipt->result->outcome);

        // 3. HEAD 401 stale_context rejection authenticates as NotApplied (retryable = false).
        $staleReq = $f->request(
            body: '',
            context: $f->context(['issued_at_unix_ms' => F::NOW - WireSignatureVerifier::MAX_SKEW_MS - 1]),
            operation: $headOp,
        );
        $staleRes = $kernel->handle($staleReq, $headOp, static fn (): WireResult => self::fail('No handler'));
        self::assertSame(401, $staleRes->status);
        self::assertSame('', $staleRes->body);
        $staleReceipt = $sender->verifyResponse($staleReq, F::TARGET_CELL, $staleRes);
        self::assertSame(401, $staleReceipt->result->status);
        self::assertSame(WireOutcome::NotApplied, $staleReceipt->result->outcome);
        self::assertFalse($staleReceipt->result->problem->retryable ?? true);

        // 4. HEAD 503 replay_guard_unavailable rejection authenticates as NotApplied (retryable = true).
        $nullStoreKernel = new WireKernel(
            new \FlexChassis\Wire\WireProtocol(
                $f->headerConfig(F::TARGET_CELL),
                $f,
                static fn (): int => F::NOW,
                static fn (): int => 0,
                nonceStore: null,
                requireReadReplayProtection: true,
            ),
            new SQLiteConnection(new PDO('sqlite::memory:')),
            new WireCommandStore('integration', 'test_wire_commands', false),
            $this->createStub(AuthorizerInterface::class),
            $this->createStub(EpochFenceReaderInterface::class),
            F::scope(...),
        );
        $unavailableRes = $nullStoreKernel->handle($headReq, $headOp, static fn (): WireResult => self::fail('No handler'));
        self::assertSame(503, $unavailableRes->status);
        self::assertSame('', $unavailableRes->body);
        $unavailableReceipt = $sender->verifyResponse($headReq, F::TARGET_CELL, $unavailableRes);
        self::assertSame(503, $unavailableReceipt->result->status);
        self::assertSame(WireOutcome::NotApplied, $unavailableReceipt->result->outcome);
        self::assertTrue($unavailableReceipt->result->problem->retryable ?? false);

        // 5. Tampered or unsigned HEAD empty response still degrades to 502 Unknown.
        self::assertSame(
            WireOutcome::Unknown,
            $sender->verifyResponse($headReq, F::TARGET_CELL, new WireResponse(200, [], ''))->result->outcome,
        );
        self::assertSame(
            WireOutcome::Unknown,
            $sender->verifyResponse($headReq, F::TARGET_CELL, new WireResponse(404, $headRes->headers, ''))->result->outcome,
        );
        $tamperedReplayed = $headRes->headers;
        $tamperedReplayed['AppWire-Replayed'] = 'true';
        self::assertSame(
            WireOutcome::Unknown,
            $sender->verifyResponse($headReq, F::TARGET_CELL, new WireResponse(200, $tamperedReplayed, ''))->result->outcome,
        );
    }

    /** @return array{WireResponse, string} */
    private function sendViaLoopbackSocket(WireRequest $request, string $rawHttpResponse, int $timeoutMs): array
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($socket, 'Failed to open local loopback socket: '.$errstr);

        try {
            $address = stream_socket_get_name($socket, false);
            self::assertIsString($address);
            stream_set_blocking($socket, false);

            $capturedRawRequest = '';
            $transport = new CurlWireTransport(
                [F::TARGET_CELL => 'http://'.$address],
                curl_init(...),
                static function (\CurlHandle $ch) use ($socket, $rawHttpResponse, &$capturedRawRequest): string|bool {
                    $mh = curl_multi_init();
                    curl_multi_add_handle($mh, $ch);
                    $clientConn = null;
                    $responded = false;
                    $deadline = hrtime(true) + 2_000_000_000;

                    do {
                        $status = curl_multi_exec($mh, $active);
                        if ($clientConn === null) {
                            $accepted = @stream_socket_accept($socket, 0);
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
                                fwrite($clientConn, $rawHttpResponse);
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

            return [$transport->send($request, F::TARGET_CELL, $timeoutMs), $capturedRawRequest];
        } finally {
            fclose($socket);
        }
    }
}
