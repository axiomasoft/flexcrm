<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Fault;

use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Database\RlsSessionContext;
use DateTimeImmutable;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\SaasBilling\Application\RelayBillableFeedHandler;
use FlexCrm\Modules\SaasBilling\Contracts\UsageRelayPort;
use FlexCrm\Modules\SaasBilling\Infrastructure\Usage\Ed25519WindowClosureVerifier;
use FlexCrm\Modules\SaasBilling\Tests\Feature\BillableFeedPostgresFixture;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Data\BillableWindow;
use Throwable;

require_once dirname(__DIR__).'/Feature/BillableFeedUsageFactV2Test.php';

#[Group('postgres')]
final class FinancialCrashRecoveryReplayDrillTest extends BillableFeedPostgresFixture
{
    private const int CRASHED_AFTER_COMMIT = 77;

    public function test_a_fresh_process_replays_committed_billium_custody_before_advancing_cursor(): void
    {
        $caller = self::caller();
        $envelope = $this->seedClosureKey($caller);
        $cursor = tempnam(sys_get_temp_dir(), 'p84-checkpoint-');
        self::assertIsString($cursor);
        try {
            $pid = pcntl_fork();
            self::assertGreaterThanOrEqual(0, $pid);
            if ($pid === 0) {
                try {
                    $this->worker($caller, $envelope, $cursor, crashAfterCommit: true);
                } catch (Throwable $failure) {
                    fwrite(STDERR, $failure->getMessage().PHP_EOL);
                }
                exit(78);
            }
            self::assertSame($pid, pcntl_waitpid($pid, $status));
            self::assertTrue(pcntl_wifexited($status));
            self::assertSame(self::CRASHED_AFTER_COMMIT, pcntl_wexitstatus($status));
            self::assertSame('', file_get_contents($cursor));

            $committed = $this->committed($caller);
            self::assertCount(1, $committed['observations']);
            self::assertSame(1, $committed['usage']['count']);
            self::assertSame('1.252500000', $committed['usage']['quantity']);
            self::assertSame([251], $committed['lines']);
            $observed = json_decode($committed['observations'][0]->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('1', $observed['producer_seq_watermark']);
            self::assertSame($envelope['signature_ed25519'], $observed['signature_ed25519']);

            $this->worker($caller, $envelope, $cursor, crashAfterCommit: false);
            $replayed = $this->committed($caller);
            self::assertEquals($committed, $replayed);
            self::assertSame((string) $committed['observations'][0]->id, file_get_contents($cursor));
            self::assertSame(0, array_sum($replayed['lines']) - array_sum($committed['lines']));
        } finally {
            unlink($cursor);
        }
    }

    private function worker(Caller $caller, array $envelope, string $cursor, bool $crashAfterCommit): void
    {
        [$ingester, $usage, $connection, $databases, $runner] = $this->billium($caller);
        $metric = self::metric($caller);
        $usage->registerMetric($metric);
        $line = self::line($metric->digest);
        $window = new BillableWindow(self::SPACE, self::WINDOW, 'p84', 'october',
            new DateTimeImmutable('2026-10-01T00:00:00Z'), new DateTimeImmutable('2026-11-01T00:00:00Z'),
            'sealed', 1, '1', new Ref('flexcrm', 'seller', $caller->sellerRef), 'test', new Ref('flexcrm', 'source', self::SOURCE));
        $verifier = new Ed25519WindowClosureVerifier($databases, new JcsCanonicalizer());
        // Test source and local cursor. The destination below is the committed Billium runtime.
        $relay = $this->createStub(UsageRelayPort::class);
        $relay->method('window')->willReturn($window);
        $relay->method('completed')->willReturn(false);
        $relay->method('position')->willReturn('0');
        $relay->method('poll')->willReturnCallback(
            static fn (object $window, string $position): array => $position === '0' ? [['sequence' => '1', 'line' => $line]] : [],
        );
        $relay->method('ingest')->willReturnCallback(static fn (object $window, object $line): string => $ingester->ingest($line, self::SOURCE));
        $relay->method('closure')->willReturn($envelope);
        $relay->method('observe')->willReturnCallback(
            static function (object $window, array $envelope, string $position) use ($verifier, $caller, $ingester): array {
                $proof = $verifier->verify($envelope);
                $proof->assertDestination(self::SPACE, self::WINDOW, $caller->installationRef, $caller->sellerRef, 'test', self::SOURCE);
                self::assertSame($position, $proof->claims['producer_seq_watermark']);
                return ['observation_id' => $ingester->observe($caller, $window, $proof, $envelope), 'generation' => 1, 'watermark' => $position];
            },
        );
        $relay->method('checkpoint')->willReturnCallback(
            static function (object $window, array $receipt) use ($caller, $connection, $databases, $runner, $crashAfterCommit, $cursor): void {
                // Another billing reader may observe and rate the committed window before the relay has checkpointed it.
                self::invoiceOverage($caller, $connection, $databases, $runner);
                if ($crashAfterCommit) {
                    exit(self::CRASHED_AFTER_COMMIT);
                }
                if (file_put_contents($cursor, (string) $receipt['observation_id'], LOCK_EX) === false) {
                    throw new RuntimeException('Unable to persist the drill checkpoint.');
                }
            },
        );

        self::assertTrue((new RelayBillableFeedHandler($relay))->handle(self::SPACE, self::WINDOW));
    }

    private function seedClosureKey(Caller $caller): array
    {
        $pair = sodium_crypto_sign_keypair();
        $keyId = 'flexcrm:ed25519:2026-11:p84-'.bin2hex(random_bytes(8));
        $this->owner()->table('entitlements.cp_signing_keys')->insert([
            'key_id' => $keyId, 'purpose' => 'billable_feed', 'status' => 'verify_only',
            'public_key_hex' => bin2hex(sodium_crypto_sign_publickey($pair)), 'secret_ref' => 'secret://p84-test',
            'activated_at' => '2026-10-01T00:00:00Z',
        ]);
        $line = self::line(self::metric($caller)->digest);
        $claims = [
            'event_type' => 'metering.usage.window_closed', 'key_id' => $keyId, 'space_id' => self::SPACE, 'window_id' => self::WINDOW,
            'installation_ref' => $caller->installationRef, 'seller_ref' => $caller->sellerRef, 'environment' => 'test', 'source_ref' => self::SOURCE,
            'generation' => 1, 'producer_seq_watermark' => '1', 'fact_count' => '1',
            'range_start' => '2026-10-01T00:00:00.000000Z', 'range_end' => '2026-11-01T00:00:00.000000Z',
            'complete_at' => '2026-11-01T00:15:00.000000Z', 'manifest_digest' => str_repeat('a', 64), 'prior_manifest_digest' => null,
            'facts_merkle_digest' => hash('sha256', "\0".hex2bin($line->digest)),
        ];
        $payload = (new JcsCanonicalizer())->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR), zeroFloat: true);

        return ['payload_jcs' => $payload, 'signature_ed25519' => bin2hex(sodium_crypto_sign_detached($payload, sodium_crypto_sign_secretkey($pair)))];
    }

    private function committed(Caller $caller): array
    {
        [, , $db] = $this->billium($caller);
        $observations = $db->transaction(static function () use ($db, $caller): array {
            RlsSessionContext::apply($db, $caller);

            return $db->table('billing.billium_feed_observation_command')->useWritePdo()
                ->where('installation_ref', $caller->installationRef)->get(['id', 'payload', 'proof_digest'])->all();
        });

        return ['usage' => self::usageBalance($db, $caller), 'observations' => $observations, 'lines' => self::invoiceLines($db, $caller)];
    }
}
