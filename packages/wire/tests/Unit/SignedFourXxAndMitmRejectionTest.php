<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Unit;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Server\WireKernel;
use FlexChassis\Wire\Signing\WireSignatureVerifier;
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SignedFourXxAndMitmRejectionTest extends TestCase
{
    /** @return iterable<string, array{callable(F): array{WireRequest, WireOperation}, int, string}> */
    public static function deterministicFourXxCases(): iterable
    {
        yield 'duplicate_json_key' => [
            static function (F $f): array {
                $op = F::operation();
                $base = $f->request(operation: $op);
                $dupBody = '{"a":1,"a":2}';
                $digest = JcsDigest::PREFIX.hash('sha256', $dupBody);
                $req = F::header(
                    new WireRequest($base->method, $base->path, $base->headers, $dupBody),
                    'AppWire-Content-Digest',
                    $digest,
                );

                return [$f->resign($req, 'active'), $op];
            },
            400,
            'duplicate_json_key',
        ];

        yield 'invalid_route' => [
            static function (F $f): array {
                $sentOp = new WireOperation('records.item.other', 'POST', '/internal/v1/records/items/other');
                $registeredOp = F::operation();

                return [$f->request(operation: $sentOp), $registeredOp];
            },
            400,
            'invalid_route',
        ];

        yield 'invalid_deadline' => [
            static function (F $f): array {
                $op = F::operation();
                $req = F::header($f->request(operation: $op), 'AppWire-Deadline-Remaining-Ms', 'invalid');

                return [$req, $op];
            },
            400,
            'invalid_deadline',
        ];

        yield 'invalid_signature' => [
            static function (F $f): array {
                $op = F::operation();
                $req = F::header(
                    $f->request(operation: $op),
                    'AppWire-Signature',
                    'v1;kid=retired-unknown;sig='.str_repeat('a', 64),
                );

                return [$req, $op];
            },
            401,
            'invalid_signature',
        ];

        yield 'stale_context' => [
            static function (F $f): array {
                $op = F::operation();
                $staleContext = $f->context(['issued_at_unix_ms' => F::NOW - WireSignatureVerifier::MAX_SKEW_MS - 1]);
                $req = $f->request(context: $staleContext, operation: $op);

                return [$req, $op];
            },
            401,
            'stale_context',
        ];
    }

    /**
     * @param callable(F): array{WireRequest, WireOperation} $scenario
     */
    #[DataProvider('deterministicFourXxCases')]
    public function testDeterministicPreHandlerFourXxReturnsSignedRejectionVerifiedAsNotApplied(
        callable $scenario,
        int $expectedStatus,
        string $expectedCode,
    ): void {
        $f = new F();
        $kernel = $this->kernel($f);
        [$request, $operation] = $scenario($f);

        $response = $kernel->handle(
            $request,
            $operation,
            static fn (): WireResult => self::fail('Handler must not run on rejected request.'),
        );

        self::assertSame($expectedStatus, $response->status);
        self::assertSame('application/json', $response->headers['Content-Type'] ?? null);
        self::assertNotEmpty($response->headers['AppWire-Signature'] ?? null);

        $decoded = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('request_rejection', $decoded['envelope_kind'] ?? null);
        self::assertSame('not_applied', $decoded['outcome'] ?? null);

        $sender = $f->protocol(F::CALLER_CELL);
        $receipt = $sender->verifyResponse($request, F::TARGET_CELL, $response);

        self::assertSame(WireOutcome::NotApplied, $receipt->result->outcome);
        self::assertSame($expectedStatus, $receipt->result->status);
        self::assertSame($expectedCode, $receipt->result->problem->error_code ?? null);
        self::assertFalse($receipt->result->problem->retryable ?? true);
    }

    public function testMissingCorrelationHeadersStillProduceSignedRequestRejectionNeverUnsignedBadRequest(): void
    {
        $f = new F();
        $kernel = $this->kernel($f);
        $base = $f->request();
        $stripped = F::header(F::header(F::header($base, 'AppWire-Operation-Id', null), 'AppWire-Signature', null), 'AppWire-Content-Digest', 'malformed');

        $response = $kernel->handle(
            $stripped,
            F::operation(),
            static fn (): WireResult => self::fail('Handler must not execute.'),
        );

        self::assertSame(401, $response->status);
        self::assertSame('application/json', $response->headers['Content-Type'] ?? null);
        self::assertNotEmpty($response->headers['AppWire-Signature'] ?? null);

        $decoded = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('request_rejection', $decoded['envelope_kind'] ?? null);
        self::assertSame('not_applied', $decoded['outcome'] ?? null);

        $receipt = $f->protocol(F::CALLER_CELL)->verifyResponse($stripped, F::TARGET_CELL, $response);
        self::assertSame(WireOutcome::NotApplied, $receipt->result->outcome);
        self::assertFalse($receipt->result->problem->retryable ?? true);
    }

    public function testPostAdmissionSignedV1ResponseFourXxIsVerifiedAsNotApplied(): void
    {
        $f = new F();
        $receiver = $f->protocol(F::TARGET_CELL);
        $sender = $f->protocol(F::CALLER_CELL);
        $request = $f->request();
        $call = $receiver->verifyRequest($request, F::operation());

        $response = $receiver->response(
            $call,
            $receiver->failure(new WireError('domain_validation_failed', 422, 'Unprocessable input.', retryable: false), $call->traceparent),
        );

        $receipt = $sender->verifyResponse($request, F::TARGET_CELL, $response);
        self::assertSame(WireOutcome::NotApplied, $receipt->result->outcome);
        self::assertSame(422, $receipt->result->status);
        self::assertSame('domain_validation_failed', $receipt->result->problem->error_code ?? null);
        self::assertFalse($receipt->result->problem->retryable ?? true);
    }

    public function testUnsignedMitmOrProxyFourXxAndFiveOhTwoBecomeRetryableUnknown(): void
    {
        $f = new F();
        $sender = $f->protocol(F::CALLER_CELL);
        $request = $f->request();

        $unsigned400 = $f->protocol(F::TARGET_CELL)->badRequest(
            new WireError('proxy_bad_request', 400, 'Proxy rejected malformed hop.', retryable: false),
        );
        $unsigned502 = new WireResponse(502, ['Content-Type' => 'text/html'], '<html>Bad Gateway</html>');

        foreach ([$unsigned400, $unsigned502] as $mitmResponse) {
            $receipt = $sender->verifyResponse($request, F::TARGET_CELL, $mitmResponse);
            self::assertSame(WireOutcome::Unknown, $receipt->result->outcome);
            self::assertSame(502, $receipt->result->status);
            self::assertSame('response_signature_invalid', $receipt->result->problem->error_code ?? null);
            self::assertTrue($receipt->result->problem->retryable ?? false);
        }
    }

    public function testInFlightRequestTamperingRejectedByServerBecomesUnknownOnOriginalCaller(): void
    {
        $f = new F();
        $kernel = $this->kernel($f);
        $sender = $f->protocol(F::CALLER_CELL);
        $originalRequest = $f->request(body: '{"name":"Legitimate"}');

        // Proxy/MITM corrupts the HTTP body in transit while preserving the caller's headers.
        $corruptedInTransit = new WireRequest(
            $originalRequest->method,
            $originalRequest->path,
            $originalRequest->headers,
            '{"name":"CorruptedInTransit"}',
        );

        $serverRejection = $kernel->handle(
            $corruptedInTransit,
            F::operation(),
            static fn (): WireResult => self::fail('Handler must not run.'),
        );
        self::assertSame(400, $serverRejection->status);

        // Because request_hash binds the raw bytes received by the server, the original caller detects in-flight corruption!
        $receipt = $sender->verifyResponse($originalRequest, F::TARGET_CELL, $serverRejection);
        self::assertSame(WireOutcome::Unknown, $receipt->result->outcome);
        self::assertSame(502, $receipt->result->status);
        self::assertSame('response_signature_invalid', $receipt->result->problem->error_code ?? null);
        self::assertTrue($receipt->result->problem->retryable ?? false);
    }

    public function testPreHandlerFourXxRejectionUsesV1ResponseDomainSeparatorAndRejectsLegacyDomain(): void
    {
        $f = new F();
        $kernel = $this->kernel($f);
        $sender = $f->protocol(F::CALLER_CELL);
        $verifier = new WireSignatureVerifier($f);
        $jcs = new JcsCanonicalizer();

        $badDeadlineReq = F::header($f->request(), 'AppWire-Deadline-Remaining-Ms', 'invalid');
        $response = $kernel->handle(
            $badDeadlineReq,
            F::operation(),
            static fn (): WireResult => self::fail('Handler must not run.'),
        );
        self::assertSame(400, $response->status);

        $decoded = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $signature = $decoded['signature_hmac_sha256'] ?? null;
        self::assertIsString($signature);
        unset($decoded['signature_hmac_sha256']);

        $canonicalUnsigned = $jcs->canonicalize(json_encode($decoded, JSON_THROW_ON_ERROR), true);
        $expectedV1ResponseSigningString = "v1-response\n"
            .($badDeadlineReq->header('AppWire-Signature') ?? '')
            ."\n".$response->status
            ."\n".JcsDigest::ofCanonical($canonicalUnsigned)->value;

        $verifier->verify(F::TARGET_CELL, $signature, $expectedV1ResponseSigningString);

        $receipt = $sender->verifyResponse($badDeadlineReq, F::TARGET_CELL, $response);
        self::assertSame(WireOutcome::NotApplied, $receipt->result->outcome);
        self::assertSame(400, $receipt->result->status);
        self::assertFalse($receipt->result->problem->retryable ?? true);

        // Legacy 'wire-rejection/v1' domain separator must NOT authenticate.
        $legacySig = 'v1;kid=active;sig='.$f->signingKey(F::TARGET_CELL)->mac(
            "wire-rejection/v1\n".$response->status."\n".hash('sha256', $canonicalUnsigned),
        );
        $legacyPayload = $decoded + ['signature_hmac_sha256' => $legacySig];
        $legacyResponse = new WireResponse(
            $response->status,
            ['AppWire-Signature' => $legacySig, 'Content-Type' => 'application/json'],
            json_encode($legacyPayload, JSON_THROW_ON_ERROR),
        );
        $legacyReceipt = $sender->verifyResponse($badDeadlineReq, F::TARGET_CELL, $legacyResponse);
        self::assertSame(WireOutcome::Unknown, $legacyReceipt->result->outcome);
        self::assertSame(502, $legacyReceipt->result->status);
    }

    public function testOversizedBodyOversizedHeaderAndRepeatedHeaderRejectionsAuthenticateCleanly(): void
    {
        $f = new F();
        $kernel = $this->kernel($f);
        $sender = $f->protocol(F::CALLER_CELL);
        $op = F::operation();

        // 1. Oversized body (> 4 MiB): authenticates cleanly on matching client request, detects tampering past 4 KiB.
        $oversizedBody = '{"blob":"'.str_repeat('x', 4_300_000).'"}';
        $base = $f->request();
        $oversizedBodyReq = new WireRequest($base->method, $base->path, $base->headers, $oversizedBody);
        $oversizedBodyResp = $kernel->handle($oversizedBodyReq, $op, static fn (): WireResult => self::fail('No handler'));
        self::assertSame(400, $oversizedBodyResp->status);

        $oversizedBodyReceipt = $sender->verifyResponse($oversizedBodyReq, F::TARGET_CELL, $oversizedBodyResp);
        self::assertSame(WireOutcome::NotApplied, $oversizedBodyReceipt->result->outcome);
        self::assertSame(400, $oversizedBodyReceipt->result->status);
        self::assertFalse($oversizedBodyReceipt->result->problem->retryable ?? true);

        $tamperedLateByte = substr_replace($oversizedBody, 'Y', 4_250_000, 1);
        $tamperedBodyReq = new WireRequest($base->method, $base->path, $base->headers, $tamperedLateByte);
        self::assertSame(
            WireOutcome::Unknown,
            $sender->verifyResponse($tamperedBodyReq, F::TARGET_CELL, $oversizedBodyResp)->result->outcome,
        );

        // 2. Oversized header (> 16 KiB): authenticates cleanly on matching client request, detects tampering past 16 KiB.
        $oversizedHeaderVal = str_repeat('h', 20_000);
        $oversizedHeaderReq = F::header($base, 'AppWire-Idempotency-Key', $oversizedHeaderVal);
        $oversizedHeaderResp = $kernel->handle($oversizedHeaderReq, $op, static fn (): WireResult => self::fail('No handler'));
        self::assertSame(400, $oversizedHeaderResp->status);

        $oversizedHeaderReceipt = $sender->verifyResponse($oversizedHeaderReq, F::TARGET_CELL, $oversizedHeaderResp);
        self::assertSame(WireOutcome::NotApplied, $oversizedHeaderReceipt->result->outcome);
        self::assertFalse($oversizedHeaderReceipt->result->problem->retryable ?? true);

        $tamperedHeaderReq = F::header($base, 'AppWire-Idempotency-Key', substr_replace($oversizedHeaderVal, 'Z', 19_000, 1));
        self::assertSame(
            WireOutcome::Unknown,
            $sender->verifyResponse($tamperedHeaderReq, F::TARGET_CELL, $oversizedHeaderResp)->result->outcome,
        );

        // 3. Repeated header: authenticates cleanly on matching client request, detects tampering on second value.
        $sig = $base->header('AppWire-Signature');
        self::assertIsString($sig);
        $repeatedReq = new WireRequest(
            $base->method,
            $base->path,
            [...$base->headers, 'appwire-signature' => [$sig.'_second']],
            $base->body,
        );
        $repeatedResp = $kernel->handle($repeatedReq, $op, static fn (): WireResult => self::fail('No handler'));
        self::assertSame(400, $repeatedResp->status);

        $repeatedReceipt = $sender->verifyResponse($repeatedReq, F::TARGET_CELL, $repeatedResp);
        self::assertSame(WireOutcome::NotApplied, $repeatedReceipt->result->outcome);
        self::assertSame('invalid_header', $repeatedReceipt->result->problem->error_code ?? null);
        self::assertFalse($repeatedReceipt->result->problem->retryable ?? true);

        $tamperedRepeatedReq = new WireRequest(
            $base->method,
            $base->path,
            [...$base->headers, 'appwire-signature' => [$sig.'_tampered']],
            $base->body,
        );
        self::assertSame(
            WireOutcome::Unknown,
            $sender->verifyResponse($tamperedRepeatedReq, F::TARGET_CELL, $repeatedResp)->result->outcome,
        );
    }

    private function kernel(F $f): WireKernel
    {
        return new WireKernel(
            $f->protocol(F::TARGET_CELL),
            new SQLiteConnection(new PDO('sqlite::memory:')),
            new WireCommandStore('integration', 'test_wire_commands', false),
            $this->createStub(AuthorizerInterface::class),
            $this->createStub(EpochFenceReaderInterface::class),
            F::scope(...),
        );
    }
}
