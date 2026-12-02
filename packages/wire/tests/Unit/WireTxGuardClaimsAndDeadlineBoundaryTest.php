<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Unit;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireDeadlineClass;
use FlexChassis\Wire\Client\WireInTransactionException;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Testing\ContractDouble;
use FlexChassis\Wire\Testing\DoubleServer;
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireRequest;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class WireTxGuardClaimsAndDeadlineBoundaryTest extends TestCase
{
    public function testCallRefusesEveryActiveConnectionBeforeParsingOrSending(): void
    {
        $fixture = new F();
        $transport = new ContractDouble(new DoubleServer($fixture->protocol(), F::operation()));
        $default = new SQLiteConnection(new PDO('sqlite::memory:'));
        $tenant = new SQLiteConnection(new PDO('sqlite::memory:'));
        $client = new WireClient($fixture->protocol(F::CALLER_CELL), $transport, static fn (): array => [$default, $tenant]);

        $tenant->transaction(function () use ($client, $fixture): void {
            try {
                $receipt = $client->call(F::operation(), $fixture->context(), 'invalid', 'ignored', 'invalid JSON');
                self::fail('The call ran inside SQL and returned '.$receipt->result->status);
            } catch (WireInTransactionException $error) {
                self::assertSame('wire.in_transaction', $error->errorCode);
            }
        });
        self::assertSame([], $transport->calls);
        self::assertCount(1, (new ReflectionMethod(WireClient::class, 'call'))->getAttributes('NoDiscard'));
    }

    public function testCallRefusesAnOpenRawReadTransaction(): void
    {
        $fixture = new F();
        $transport = new ContractDouble(new DoubleServer($fixture->protocol(), F::operation()));
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $read = new PDO('sqlite::memory:');
        $connection->setReadPdo($read);
        $client = new WireClient($fixture->protocol(F::CALLER_CELL), $transport, static fn (): array => [$connection]);

        $read->beginTransaction();
        try {
            self::assertSame(0, $connection->transactionLevel());
            $this->expectException(WireInTransactionException::class);
            $client->refuseInsideTransaction();
        } finally {
            $read->rollBack();
            self::assertSame([], $transport->calls);
        }
    }

    /** @return iterable<int, array{int, ?int, ?int}> */
    public static function deadlines(): iterable
    {
        yield [50, null, null];
        yield [100, null, null];
        yield [149, null, null];
        yield [150, null, null];
        yield [151, null, 1];
        yield [200, null, 50];
        yield [201, 151, 51];
    }

    #[DataProvider('deadlines')]
    public function testExactDeadlineBoundaries(int $remaining, ?int $forwarded, ?int $sql): void
    {
        $f = new F();
        $server = new DoubleServer($f->protocol(), F::operation());
        $transport = new ContractDouble($server);
        $client = new WireClient($f->protocol(F::CALLER_CELL), $transport, static fn (): array => []);
        $budget = WireDeadlineBudget::start($remaining, static fn (): int => 0);

        try {
            $receipt = $client->call(F::operation(), $f->context(), F::OPERATION_ID, F::IDEMPOTENCY_KEY, '{}', F::TRACE, budget: $budget);
            self::assertNotNull($forwarded);
            self::assertSame(200, $receipt->result->status);
            self::assertCount(1, $transport->calls);
            self::assertSame($forwarded, $transport->calls[0]['timeoutMs']);
            self::assertSame((string) $forwarded, $transport->calls[0]['request']->header('AppWire-Deadline-Remaining-Ms'));
        } catch (WireError $error) {
            self::assertNull($forwarded);
            self::assertSame('deadline_exceeded', $error->errorCode);
            self::assertSame(504, $error->status);
            self::assertSame([], $transport->calls);
        }

        if ($sql === null) {
            self::assertSame(504, $server->receive($f->request($remaining))->status);
        } else {
            $call = $f->protocol()->verifyRequest($f->request($remaining), F::operation());
            self::assertSame($remaining, $call->admittedBudgetMs);
            self::assertSame($sql, $call->deadline->statementTimeoutMs());
            self::assertSame(200, $server->receive($f->request($remaining))->status);
        }
    }

    public function testMonotonicTimeAndDeadlineClasses(): void
    {
        $ns = 100_000_000;
        $clock = static function () use (&$ns): int { return $ns; };
        $budget = WireDeadlineBudget::start(10_000, $clock);
        self::assertSame(8000, $budget->outboundMs(WireDeadlineClass::Sensitive));
        self::assertSame(2000, $budget->outboundMs(WireDeadlineClass::Standard));
        $ns += 9_799_000_000;
        self::assertSame(151, $budget->outboundMs(WireDeadlineClass::Sensitive));
        $ns += 1_000_000;
        $this->expectException(WireError::class);
        $budget->outboundMs(WireDeadlineClass::Sensitive);
    }

    /** @return iterable<string, array{string}> */
    public static function requiredClaims(): iterable
    {
        foreach (array_keys(F::claims()) as $claim) {
            yield $claim => [$claim];
        }
    }

    #[DataProvider('requiredClaims')]
    public function testEveryRequiredClaimFailsClosedWhenMissing(string $claim): void
    {
        $f = new F();
        $claims = F::claims();
        unset($claims[$claim]);
        // Preserve the field count to test the individual mandatory name and reject aliases.
        $claims['unknown_claim'] = 'unknown';
        $request = self::withClaims($f, $claims);

        self::assertSame(401, (new DoubleServer($f->protocol(), F::operation()))->receive($request)->status);
    }

    public function testSignatureAudienceClockSkewAndDualKidOverlap(): void
    {
        $f = new F();
        $server = new DoubleServer($f->protocol(), F::operation());
        $valid = $f->request();
        $forged = F::header($valid, 'AppWire-Signature', 'v1;kid=active;sig='.str_repeat('0', 64));
        self::assertSame(401, $server->receive($forged)->status);
        self::assertSame(401, $server->receive(F::header($valid, 'AppWire-Signature', null))->status);
        $knownMac = $valid->header('AppWire-Signature');
        self::assertIsString($knownMac);
        self::assertSame(401, $server->receive(F::header($valid, 'AppWire-Signature', str_replace('kid=active', 'kid=retired', $knownMac)))->status);
        self::assertSame(401, $server->receive(F::header($valid, 'AppWire-Idempotency-Key', 'at1:other'))->status);
        self::assertSame(401, $server->receive(F::header($valid, 'AppWire-Deadline-Remaining-Ms', '501'))->status);
        self::assertSame(200, $server->receive($f->request(kid: 'retiring'))->status);
        self::assertSame(403, $server->receive($f->request(context: $f->context(['audience_cell' => F::PEER_CELL])))->status);

        foreach ([-30_001 => 401, -30_000 => 200, 30_000 => 200, 30_001 => 401] as $offset => $status) {
            self::assertSame($status, $server->receive($f->request(context: $f->context(['issued_at_unix_ms' => F::NOW + $offset])))->status);
        }
    }

    public function testAccountLevelControlCallsAndHopCeiling(): void
    {
        $f = new F();
        $cp = $f->protocol(F::CONTROL_CELL);
        $accountOp = F::operation(accountLevel: true);
        $claims = array_replace(F::claims(), [
            'audience_cell' => F::CONTROL_CELL, 'scope_mode' => 'system',
            'scope_id' => null, 'active_role_id' => null, 'active_role_slug' => null, 'hop_count' => 2,
        ]);
        $request = self::withClaims($f, $claims);
        $call = $cp->verifyRequest($request, $accountOp);
        self::assertNull($call->context->activeRoleSlug);
        self::assertSame(2, $call->context->hopCount);
        self::assertSame(401, (new DoubleServer($cp, F::operation()))->receive($request)->status);
        self::assertSame(401, (new DoubleServer($f->protocol(), $accountOp))->receive(
            self::withClaims($f, array_replace($claims, ['audience_cell' => F::TARGET_CELL])),
        )->status);
        self::assertSame(401, (new DoubleServer($cp, $accountOp))->receive(
            self::withClaims($f, array_replace($claims, ['hop_count' => 3])),
        )->status);
    }

    public function testDuplicatePayloadRejectionAndDigestVerification(): void
    {
        $f = new F();
        $server = new DoubleServer($f->protocol(), F::operation());
        $valid = $f->request();
        foreach (['{"amount":1,"amount":999}', '{"name":"Other"}', '{"name":1.0}'] as $body) {
            $invalid = new WireRequest($valid->method, $valid->path, $valid->headers, $body);
            self::assertSame(400, $server->receive($invalid)->status);
        }
        $header = $valid->header('AppWire-Signature');
        self::assertIsString($header);
        $repeated = new WireRequest($valid->method, $valid->path, [...$valid->headers, 'appwire-signature' => [$header]], $valid->body);
        self::assertSame(400, $server->receive($repeated)->status);
    }

    /** @param array<string, int|string|null> $claims */
    private static function withClaims(F $f, array $claims): WireRequest
    {
        $canonical = (new JcsCanonicalizer())->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR));
        $encoded = rtrim(strtr(base64_encode($canonical), '+/', '-_'), '=');

        return $f->resign(F::header($f->request(), 'AppWire-Context', $encoded), 'active');
    }
}
