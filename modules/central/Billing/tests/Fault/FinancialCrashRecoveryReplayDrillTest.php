<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Fault;

use DateTimeImmutable;
use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Application\RelayBillableFeedHandler;
use FlexCrm\Modules\Billing\Contracts\UsageRelay;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Modules\Billing\Domain\WindowClosureAttestation;
use FlexCrm\Modules\Billing\Tests\Feature\BillableFeedUsageFactV2Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Data\BillableWindow;

require_once dirname(__DIR__).'/Feature/BillableFeedUsageFactV2Test.php';

final class FinancialCrashRecoveryReplayDrillTest extends TestCase
{
    public function test_relay_replays_idempotently_when_checkpoint_is_delayed_after_remote_commit(): void
    {
        $scope = BillableFeedUsageFactV2Test::scope();
        $line = BillableFeedUsageFactV2Test::line(BillableFeedUsageFactV2Test::metricDigest());
        $requests = [];
        [$ingester] = BillableFeedUsageFactV2Test::ingester($scope, $requests);

        $claims = [
            'event_type' => 'metering.usage.window_closed',
            'key_id' => 'flexcrm:ed25519:2026-11:p84',
            'space_id' => BillableFeedUsageFactV2Test::SPACE,
            'window_id' => BillableFeedUsageFactV2Test::WINDOW,
            'installation_ref' => $scope->installationRef,
            'seller_ref' => $scope->sellerRef,
            'environment' => $scope->environment,
            'source_ref' => BillableFeedUsageFactV2Test::SOURCE,
            'generation' => 1,
            'producer_seq_watermark' => '1',
            'fact_count' => '1',
            'range_start' => '2026-10-01T00:00:00.000000Z',
            'range_end' => '2026-11-01T00:00:00.000000Z',
            'complete_at' => '2026-11-01T00:15:00.000000Z',
            'manifest_digest' => str_repeat('a', 64),
            'prior_manifest_digest' => null,
            'facts_merkle_digest' => hash('sha256', "\0".hex2bin($line->digest)),
        ];
        $payload = (new JcsCanonicalizer())->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR), zeroFloat: true);
        $envelope = ['payload_jcs' => $payload, 'signature_ed25519' => str_repeat('b', 128)];
        $proof = new WindowClosureAttestation(
            $claims,
            new DateTimeImmutable('2026-10-01T00:00:00Z'),
            new DateTimeImmutable('2026-11-01T00:00:00Z'),
        );
        $window = new BillableWindow(
            BillableFeedUsageFactV2Test::SPACE,
            BillableFeedUsageFactV2Test::WINDOW,
            'p84',
            'october',
            new DateTimeImmutable('2026-10-01T00:00:00Z'),
            new DateTimeImmutable('2026-11-01T00:00:00Z'),
            'sealed',
            1,
            '1',
            new Ref('flexcrm', 'seller', $scope->sellerRef),
            'test',
            new Ref('flexcrm', 'source', BillableFeedUsageFactV2Test::SOURCE),
        );

        $checkpoint = '';
        $crashOnCheckpoint = true;
        $relay = $this->createStub(UsageRelay::class);
        $relay->method('window')->willReturn($window);
        $relay->method('completed')->willReturn(false);
        $relay->method('position')->willReturn('0');
        $relay->method('poll')->willReturnCallback(
            static fn (object $w, string $pos): array => $pos === '0' ? [['sequence' => '1', 'line' => $line]] : [],
        );
        $relay->method('ingest')->willReturnCallback(
            static fn (object $w, object $l): string => $ingester->ingest($scope, $l, BillableFeedUsageFactV2Test::SOURCE),
        );
        $relay->method('closure')->willReturn($envelope);
        $relay->method('observe')->willReturnCallback(
            static function (object $w, array $env, string $pos) use ($ingester, $window, $proof): array {
                $observed = $ingester->observe($window, $proof, $env, $pos);

                return [
                    'observation_id' => $observed['evidenceSeq'],
                    'receipt_ref' => $observed['receiptRef'],
                    'generation' => 1,
                    'watermark' => $observed['importedThrough'],
                ];
            },
        );
        $relay->method('checkpoint')->willReturnCallback(
            static function (object $w, array $receipt) use (&$crashOnCheckpoint, &$checkpoint): void {
                if ($crashOnCheckpoint) {
                    throw new RuntimeException('Simulated crash before checkpoint.');
                }
                $checkpoint = $receipt['receipt_ref'];
            },
        );

        $handler = new RelayBillableFeedHandler($relay);
        try {
            $handler->handle(BillableFeedUsageFactV2Test::SPACE, BillableFeedUsageFactV2Test::WINDOW);
            self::fail('Expected simulated crash.');
        } catch (RuntimeException $failure) {
            self::assertSame('Simulated crash before checkpoint.', $failure->getMessage());
            self::assertSame('', $checkpoint);
        }

        $crashOnCheckpoint = false;
        self::assertTrue($handler->handle(BillableFeedUsageFactV2Test::SPACE, BillableFeedUsageFactV2Test::WINDOW));
        self::assertSame('rcpt-window-4', $checkpoint);

        // Both attempts reuse identical idempotency keys for both usage fact and window observation.
        self::assertCount(4, $requests);
        self::assertSame($requests[0]['idempotencyKey'], $requests[2]['idempotencyKey']);
        self::assertSame($requests[1]['idempotencyKey'], $requests[3]['idempotencyKey']);
        self::assertSame($requests[0]['body']['digest'], $requests[2]['body']['digest']);
        self::assertSame($requests[1]['body']['record']['window']['manifestDigest'], $requests[3]['body']['record']['window']['manifestDigest']);
    }
}
