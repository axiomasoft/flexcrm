<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Unit;

use FlexCrm\Modules\SaasBilling\Contracts\AiFinaExportPort;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;
use FlexCrm\Modules\SaasBilling\Infrastructure\Accounting\AiFinaEventPublisher;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AiFinaEventPublisherTest extends TestCase
{
    public function test_uncertain_push_is_retried_with_the_same_payload_before_acknowledgement(): void
    {
        $scope = new BillingScope('installation', 'seller:ru', 'test');
        $fact = ['seq' => '10', 'fact' => ['sourceFactRef' => 'fact:invoice.issued:'.str_repeat('1', 32)]];
        $page = ['facts' => [$fact], 'next_seq' => '10'];
        $export = $this->createMock(AiFinaExportPort::class);
        $export->expects($this->exactly(2))->method('pull')
            ->with($scope, AiFinaExportPort::PUSH_CONSUMER, null, 100)->willReturn($page);

        $accepted = false;
        $export->expects($this->once())->method('acknowledge')
            ->with($scope, AiFinaExportPort::PUSH_CONSUMER, 10)
            ->willReturnCallback(static function (BillingScope $scope, string $consumer, int $seq) use (&$accepted): int {
                self::assertTrue($accepted);

                return $seq;
            });
        $publisher = new AiFinaEventPublisher($export);
        $attempts = [];
        $deliver = static function (string $channel, string $event, array $row) use (&$accepted, &$attempts): bool {
            $attempts[] = [$channel, $event, $row];

            return $accepted;
        };

        try {
            $publisher->publishPending($scope, $deliver);
            self::fail('Unconfirmed delivery was accepted.');
        } catch (RuntimeException $failure) {
            self::assertSame('AiFina event delivery was not confirmed.', $failure->getMessage());
        }

        $accepted = true;
        self::assertSame(1, $publisher->publishPending($scope, $deliver));
        $expected = ['billing/test/seller%3Aru/accounting-facts', 'billing.aifina.fact_emitted', $fact];
        self::assertSame([$expected, $expected], $attempts);
    }
}
