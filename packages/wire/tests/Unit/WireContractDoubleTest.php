<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Unit;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Testing\ContractDouble;
use FlexChassis\Wire\Testing\DoubleServer;
use FlexChassis\Wire\Testing\FaultMode;
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WireContractDoubleTest extends TestCase
{
    /** @return iterable<string, array{FaultMode, int, WireOutcome, bool, ?string}> */
    public static function modes(): iterable
    {
        yield 'timeout' => [FaultMode::Timeout, 504, WireOutcome::Unknown, false, 'deadline_exceeded'];
        yield 'in progress' => [FaultMode::CommandInProgress, 409, WireOutcome::NotApplied, false, 'command_in_progress'];
        yield 'unavailable' => [FaultMode::Unavailable, 503, WireOutcome::NotApplied, false, 'wire_unavailable'];
        yield 'signature' => [FaultMode::InvalidSignature, 502, WireOutcome::Unknown, false, 'response_signature_invalid'];
        yield 'replay' => [FaultMode::Replay, 200, WireOutcome::Applied, true, null];
        yield 'epoch drift' => [FaultMode::EpochDrift, 409, WireOutcome::NotApplied, false, 'wire_policy_epoch_changed'];
    }

    #[DataProvider('modes')]
    public function testFaultsAreDeterministicWithoutRetry(FaultMode $mode, int $status, WireOutcome $outcome, bool $replayed, ?string $code): void
    {
        $f = new F();
        $transport = new ContractDouble(new DoubleServer($f->protocol(), F::operation()), $mode);
        $client = new WireClient($f->protocol(F::CALLER_CELL), $transport, static fn (): array => []);
        $receipt = $client->call(
            F::operation(), $f->context(), F::OPERATION_ID, F::IDEMPOTENCY_KEY, '{"order":1}', F::TRACE,
            budget: WireDeadlineBudget::start(400, static fn (): int => 0),
        );

        self::assertSame($status, $receipt->result->status);
        self::assertSame($outcome, $receipt->result->outcome);
        self::assertSame($replayed, $receipt->replayed);
        self::assertSame($code, $receipt->result->problem->error_code ?? null);
        self::assertCount(1, $transport->calls);
        self::assertSame(F::TRACE, $transport->calls[0]['request']->header('traceparent'));
        if ($mode === FaultMode::CommandInProgress) {
            self::assertSame(1, $receipt->result->problem->retry_after ?? null);
        }
    }

    public function testReadEnvelopeWorksWithSchemaSignatureHeaderMapping(): void
    {
        $f = new F();
        $clock = static fn (): int => F::NOW;
        $sender = new WireProtocol(
            new WireHeaderConfig(F::PREFIX, F::CALLER_CELL, F::CELLS, F::CONTROL_CELL, signatureSuffix: 'Context-Sig'),
            $f,
            $clock,
            nonceStore: new InMemoryRingNonceStore(),
        );
        $receiver = new WireProtocol(
            new WireHeaderConfig(F::PREFIX, F::TARGET_CELL, F::CELLS, F::CONTROL_CELL, signatureSuffix: 'Context-Sig'),
            $f,
            $clock,
            nonceStore: new InMemoryRingNonceStore(),
        );
        $operation = F::operation(mutation: false);
        $request = $sender->request($operation, $f->context(), F::OPERATION_ID, null, '{}', 500, F::TRACE);
        self::assertNull($request->header('AppWire-Idempotency-Key'));
        self::assertNull($request->header('AppWire-Signature'));
        $call = $receiver->verifyRequest($request, $operation);
        self::assertSame($request->header('AppWire-Context-Sig'), $call->envelope()['signature_hmac_sha256']);
        self::assertSame($operation->name, $call->envelope()['operation_name']);
    }

    public function testChainedCallCarriesTraceAndDeadlineAndIncrementsHopCount(): void
    {
        $f = new F();
        $target = $f->protocol(F::PEER_CELL);
        $from = $f->protocol(F::TARGET_CELL);
        $operation = F::operation();
        $context = $f->context(['issuer_cell' => F::TARGET_CELL, 'audience_cell' => F::PEER_CELL]);
        $transport = new ContractDouble(new DoubleServer($target, $operation));
        $client = new WireClient($from, $transport, static fn (): array => []);

        $parent = $from->verifyRequest($f->request(500, context: $f->context(['hop_count' => 1])), $operation);
        $receipt = $client->call($operation, $context, F::OPERATION_ID, F::IDEMPOTENCY_KEY, '{}', parent: $parent);
        self::assertSame(200, $receipt->result->status);
        $child = $target->verifyRequest($transport->calls[0]['request'], $operation);
        self::assertSame(F::TRACE, $child->traceparent);
        self::assertSame(450, $child->admittedBudgetMs);
        self::assertSame(2, $child->context->hopCount);

        $limit = $from->verifyRequest($f->request(500, context: $f->context(['hop_count' => 2])), $operation);
        try {
            $unexpected = $client->call($operation, $context, F::OPERATION_ID, F::IDEMPOTENCY_KEY, '{}', parent: $limit);
            self::fail('Exceeded Wire hop limit: '.$unexpected->result->status);
        } catch (WireError $error) {
            self::assertSame('invalid_context', $error->errorCode);
        }
        self::assertCount(1, $transport->calls);
    }

    public function testSignedResponseBindsStatusBodyAndRequest(): void
    {
        $f = new F();
        $sender = $f->protocol(F::CALLER_CELL);
        $server = new DoubleServer($f->protocol(), F::operation());
        $request = $f->request();
        $response = $server->receive($request);
        self::assertSame('Sample', $sender->verifyResponse($request, F::TARGET_CELL, $response)->result->data->name ?? null);

        $tampered = new WireResponse($response->status, $response->headers, str_replace('Sample', 'Changed', $response->body));
        self::assertSame(WireOutcome::Unknown, $sender->verifyResponse($request, F::TARGET_CELL, $tampered)->result->outcome);
        self::assertSame(WireOutcome::Unknown, $sender->verifyResponse($request, F::TARGET_CELL, new WireResponse(202, $response->headers, $response->body))->result->outcome);
        self::assertSame(WireOutcome::Unknown, $sender->verifyResponse($f->request(), F::TARGET_CELL, $response)->result->outcome);
        self::assertSame(WireOutcome::Unknown, $sender->verifyResponse($request, F::PEER_CELL, $response)->result->outcome);
    }
}
