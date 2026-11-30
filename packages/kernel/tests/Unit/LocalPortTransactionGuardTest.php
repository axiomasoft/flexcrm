<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Unit;

require_once dirname(__DIR__).'/Fixtures/PortFixtures.php';

use Demo\Modules\Billing\Contracts\PlainCrossModulePort;
use Demo\Modules\Billing\Contracts\UnlistedAttributedPort;
use Demo\Modules\Calendar\Contracts\LocalMeetingPairAdapter;
use Demo\Modules\Calendar\Contracts\MeetingPairPort;
use Demo\Verticals\Extra\NestedVerticalPort;
use FlexChassis\Kernel\Database\CrossModuleTransactionException;
use FlexChassis\Kernel\Database\LocalPortTransactionGuard;
use FlexChassis\Kernel\Tests\Support\FakePgConnection;
use Modules\Verticals\Sample\VerticalSamplePort;
use PHPUnit\Framework\TestCase;

final class LocalPortTransactionGuardTest extends TestCase
{
    private const string HMAC_SECRET = 'test-allowlist-hmac-secret-32-bytes!';

    /**
     * @return array<string, mixed>
     */
    private function allowlist(): array
    {
        return [
            'schema_version' => 1,
            'forbidden_prefixes' => ['modules/verticals/'],
            'entries' => [
                [
                    'id' => 'meeting_pair',
                    'port' => MeetingPairPort::class,
                    'method' => 'syncPair',
                    'path' => 'modules/core/Calendar/Contracts/MeetingPairPort.php',
                    'attribute' => 'InTransactionPort',
                ],
            ],
        ];
    }

    /** @param array<string, mixed> $allowlist */
    private function signed(array $allowlist): array
    {
        $allowlist['signature'] = LocalPortTransactionGuard::signAllowlist($allowlist, self::HMAC_SECRET);

        return $allowlist;
    }

    public function test_guarded_port_without_attribute_or_allowlist_throws_inside_transaction_but_succeeds_outside(): void
    {
        $db = new FakePgConnection;
        $allowlist = $this->signed($this->allowlist());

        // Outside TX: allowed
        LocalPortTransactionGuard::refuseInsideTransaction($db, PlainCrossModulePort::class, 'mutate', $allowlist);
        $this->addToAssertionCount(1);

        $db->beginTransaction();
        try {
            // Unattributed inside TX -> refuses
            try {
                LocalPortTransactionGuard::refuseInsideTransaction($db, PlainCrossModulePort::class, 'mutate', $allowlist, self::HMAC_SECRET);
                $this->fail('Expected CrossModuleTransactionException for unattributed port.');
            } catch (CrossModuleTransactionException) {
                $this->addToAssertionCount(1);
            }

            // Attributed but NOT in allowlist -> refuses
            try {
                LocalPortTransactionGuard::refuseInsideTransaction($db, UnlistedAttributedPort::class, 'charge', $allowlist, self::HMAC_SECRET);
                $this->fail('Expected CrossModuleTransactionException for unlisted attributed port.');
            } catch (CrossModuleTransactionException) {
                $this->addToAssertionCount(1);
            }
        } finally {
            $db->rollBack();
        }
    }

    public function test_allowlisted_in_transaction_port_succeeds_inside_transaction(): void
    {
        $db = new FakePgConnection;
        $allowlist = $this->allowlist();
        $allowlist['entries'][] = ['port' => LocalMeetingPairAdapter::class, 'methods' => ['syncPair']];
        $allowlist = $this->signed($allowlist);

        $db->beginTransaction();
        try {
            LocalPortTransactionGuard::refuseInsideTransaction($db, LocalMeetingPairAdapter::class, 'syncPair', $allowlist, self::HMAC_SECRET);
            LocalPortTransactionGuard::refuseInsideTransaction($db, MeetingPairPort::class, 'syncPair', $allowlist, self::HMAC_SECRET);
            $this->addToAssertionCount(2);

            // An unattributed sibling method on the same adapter still refuses!
            $this->expectException(CrossModuleTransactionException::class);
            LocalPortTransactionGuard::refuseInsideTransaction($db, LocalMeetingPairAdapter::class, 'unattributedMethod', $allowlist, self::HMAC_SECRET);
        } finally {
            $db->rollBack();
        }
    }

    public function test_vertical_module_classes_always_throw_even_with_attribute_and_forged_allowlist_entry(): void
    {
        $db = new FakePgConnection;
        $forgedAllowlist = [
            'schema_version' => 1,
            'forbidden_prefixes' => ['modules/verticals/'],
            'entries' => [
                [
                    'id' => 'forged_vertical_1',
                    'port' => VerticalSamplePort::class,
                    'path' => 'modules/verticals/Sample/VerticalSamplePort.php',
                    'attribute' => 'InTransactionPort',
                ],
                [
                    'id' => 'forged_vertical_2',
                    'port' => NestedVerticalPort::class,
                    'path' => 'modules/core/Bypass/Fake.php',
                    'attribute' => 'InTransactionPort',
                ],
            ],
        ];

        $db->beginTransaction();
        try {
            foreach ([[VerticalSamplePort::class, 'submit'], [NestedVerticalPort::class, 'sync']] as [$cls, $method]) {
                try {
                    LocalPortTransactionGuard::refuseInsideTransaction($db, $cls, $method, $forgedAllowlist);
                    $this->fail("Expected unconditional rejection for vertical {$cls}::{$method}.");
                } catch (CrossModuleTransactionException) {
                    $this->addToAssertionCount(1);
                }
            }
        } finally {
            $db->rollBack();
        }

        $this->expectException(CrossModuleTransactionException::class);
        LocalPortTransactionGuard::assertAllowlistValid($forgedAllowlist);
    }

    public function test_signed_allowlist_hmac_verification(): void
    {
        $db = new FakePgConnection;
        $allowlist = $this->signed($this->allowlist());

        $db->beginTransaction();
        try {
            LocalPortTransactionGuard::refuseInsideTransaction($db, MeetingPairPort::class, 'syncPair', $allowlist, self::HMAC_SECRET);
            $this->addToAssertionCount(1);

            $allowlist['signature'] = str_repeat('0', 64);
            $this->expectException(CrossModuleTransactionException::class);
            LocalPortTransactionGuard::refuseInsideTransaction($db, MeetingPairPort::class, 'syncPair', $allowlist, self::HMAC_SECRET);
        } finally {
            $db->rollBack();
        }
    }

    public function test_unsigned_class_wide_and_interface_only_authorizations_are_refused(): void
    {
        $db = new FakePgConnection;
        $db->beginTransaction();
        $classWide = ['entries' => [['port' => LocalMeetingPairAdapter::class], LocalMeetingPairAdapter::class]];
        try {
            foreach ([
                [MeetingPairPort::class, $this->allowlist(), null],
                [MeetingPairPort::class, $this->allowlist(), self::HMAC_SECRET],
                [LocalMeetingPairAdapter::class, $this->signed($classWide), self::HMAC_SECRET],
                [LocalMeetingPairAdapter::class, $this->signed($this->allowlist()), self::HMAC_SECRET],
            ] as [$port, $allowlist, $secret]) {
                try {
                    LocalPortTransactionGuard::refuseInsideTransaction($db, $port, 'syncPair', $allowlist, $secret);
                    $this->fail('Expected refusal without a verified exact pair.');
                } catch (CrossModuleTransactionException) {
                    $this->addToAssertionCount(1);
                }
            }
        } finally {
            $db->rollBack();
        }
    }
}
