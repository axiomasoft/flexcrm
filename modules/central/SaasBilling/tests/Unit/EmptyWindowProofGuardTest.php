<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Entitlements\Application\CloseBillableWindowHandler;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Ed25519WindowClosureSigner;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmDeliveryEvidence;
use FlexCrm\Modules\SaasBilling\Application\RelayBillableFeedHandler;
use FlexCrm\Modules\SaasBilling\Contracts\UsageRelayPort;
use FlexCrm\Modules\SaasBilling\Infrastructure\Usage\Ed25519WindowClosureVerifier;
use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageStore;

final class EmptyWindowProofGuardTest extends TestCase
{
    public const string SPACE = '01940000-0000-7000-8000-000000000001';
    public const string WINDOW = '01940000-0000-7000-8000-000000000002';

    public function test_empty_poll_leaves_rating_window_open(): void
    {
        $relay = $this->relay();
        $relay->method('closure')->willReturn(null);
        $relay->expects($this->never())->method('observe');
        $relay->expects($this->never())->method('checkpoint');

        self::assertFalse((new RelayBillableFeedHandler($relay))->handle(self::SPACE, self::WINDOW));
    }

    public function test_verified_signed_empty_proof_reaches_checkpoint(): void
    {
        [$verifier, $envelope] = $this->signedEmpty();
        $relay = $this->relay();
        $relay->method('closure')->willReturn($envelope);
        $receipt = ['observation_id' => 91, 'generation' => 1, 'watermark' => '0'];
        $relay->expects($this->once())->method('observe')->willReturnCallback(
            static function (object $window, array $proof, string $position) use ($verifier, $receipt): array {
                self::assertSame('0', $position);
                self::assertSame('empty_window_proof_digest', $verifier->verify($proof)->proofField);

                return $receipt;
            },
        );
        $relay->expects($this->once())->method('checkpoint')->with(self::isInstanceOf(\stdClass::class), $receipt);

        self::assertTrue((new RelayBillableFeedHandler($relay))->handle(self::SPACE, self::WINDOW));
    }

    public function test_signature_tampering_leaves_the_cursor_unchanged(): void
    {
        [$verifier, $envelope] = $this->signedEmpty();
        $envelope['signature_ed25519'][0] = $envelope['signature_ed25519'][0] === 'a' ? 'b' : 'a';
        $relay = $this->relay();
        $relay->method('closure')->willReturn($envelope);
        $relay->expects($this->once())->method('observe')->willReturnCallback(
            static fn (object $window, array $proof): array => (array) $verifier->verify($proof),
        );
        $relay->expects($this->never())->method('checkpoint');

        $this->expectExceptionMessage('Unverifiable billable window signature.');
        (new RelayBillableFeedHandler($relay))->handle(self::SPACE, self::WINDOW);
    }

    public function test_signed_empty_window_with_wrong_proof_digest_is_rejected(): void
    {
        [$verifier, $envelope] = $this->signedEmpty('invalid-proof');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not commit to the sealed range');
        $verifier->verify($envelope);
    }

    public function test_open_dispatching_prevents_sealing_after_grace(): void
    {
        $window = $this->query();
        $window->method('first')->willReturn((object) [
            'starts_at' => '2026-10-01T00:00:00Z', 'ends_at' => '2026-11-01T00:00:00Z',
        ]);
        $metering = $this->query(mock: true);
        $metering->expects($this->once())->method('count')->willReturn(1);
        $db = $this->createMock(PostgresConnection::class);
        $db->method('scalar')->willReturn(true);
        $db->method('transactionLevel')->willReturn(0);
        $db->method('getConfig')->willReturn('cp_worker');
        $db->method('getDatabaseName')->willReturn('central_test');
        $db->method('getTablePrefix')->willReturn('');
        $db->expects($this->exactly(2))->method('table')->willReturnMap([
            ['entitlements.trf_stream_windows', null, $window],
            ['ai_metering.cllm_metering_records', null, $metering],
        ]);
        $handler = new CloseBillableWindowHandler(
            $this->signer($this->database($db)),
            new MockClock('2026-11-01T00:15:00Z'),
        );

        self::assertNull($handler->handle(self::SPACE, self::WINDOW, 'installation', 'seller', 'test', 'tariffler'));
    }

    private function relay(): UsageRelayPort&\PHPUnit\Framework\MockObject\MockObject
    {
        $relay = $this->createMock(UsageRelayPort::class);
        $relay->method('window')->willReturn(new \stdClass());
        $relay->method('position')->willReturn('0');
        $relay->method('poll')->willReturn([]);

        return $relay;
    }

    private function signedEmpty(?string $invalidProof = null): array
    {
        $jcs = new JcsCanonicalizer();
        $seed = hash('sha256', 'P8.4 test window signer', true);
        $publicKey = bin2hex(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));
        $key = $this->query();
        $key->method('whereIn')->willReturnSelf();
        $key->method('value')->willReturn($publicKey);
        $db = $this->createStub(PostgresConnection::class);
        $db->method('table')->willReturn($key);
        $databases = $this->database($db);
        $claims = [
            'event_type' => 'metering.usage.window_closed', 'space_id' => self::SPACE, 'window_id' => self::WINDOW,
            'installation_ref' => 'installation', 'seller_ref' => 'seller', 'environment' => 'test', 'source_ref' => 'tariffler',
            'generation' => 1, 'producer_seq_watermark' => '0', 'fact_count' => '0',
            'range_start' => '2026-10-01T00:00:00.000000Z', 'range_end' => '2026-11-01T00:00:00.000000Z',
            'complete_at' => '2026-11-01T00:15:00.000000Z', 'manifest_digest' => str_repeat('a', 64), 'prior_manifest_digest' => null,
        ];
        $claims['empty_window_proof_digest'] = hash('sha256', "tariffler:empty-window:v1\0".
            ($invalidProof ?? $jcs->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR), zeroFloat: true)));
        $envelope = $this->signer($databases)->sign($claims, 'flexcrm:ed25519:2026-11:test', $publicKey, base64_encode($seed));

        return [new Ed25519WindowClosureVerifier($databases, $jcs), $envelope];
    }

    private function signer(DatabaseManager $databases): Ed25519WindowClosureSigner
    {
        $database = new CentralDatabase($databases);

        return new Ed25519WindowClosureSigner($database, new StreamStore(new UsageStore(new QuotaStore(), new AuthorityHeads(), new CommandJournal())),
            new FlexCrmDeliveryEvidence($database), new Repository(['tariffler' => ['space_id' => self::SPACE]]), new JcsCanonicalizer());
    }

    private function database(PostgresConnection $connection): DatabaseManager
    {
        $databases = $this->createStub(DatabaseManager::class);
        $databases->method('connection')->willReturn($connection);

        return $databases;
    }

    private function query(bool $mock = false): Builder
    {
        $query = $mock ? $this->createMock(Builder::class) : $this->createStub(Builder::class);
        foreach (['useWritePdo', 'where', 'whereRaw'] as $method) {
            $query->method($method)->willReturnSelf();
        }

        return $query;
    }
}
