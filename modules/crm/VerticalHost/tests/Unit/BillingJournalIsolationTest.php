<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaOutboxDispatcher;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\LegacyAiFinaExportFacade;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\ProxymaSiblingGateway;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

final class BillingJournalIsolationTest extends TestCase
{
    private const string JOURNAL = 'billing.subledger.journal_ready.v1';

    public function test_stale_billing_event_cannot_be_queued_as_a_crm_document(): void
    {
        $db = $this->createMock(ConnectionInterface::class);
        $db->expects(self::never())->method('select');
        $event = EventEnvelope::fromArray([
            'event_id' => 'event-1',
            'event_type' => self::JOURNAL,
            'schema_version' => 1,
            'occurred_at' => '2026-12-01T00:00:00Z',
            'producer_cell' => 'central',
            'routing_scope' => 'cross_plane',
            'account_id' => 'account-1',
            'scope_id' => 'company-1',
            'origin_scope_type' => 'company',
            'origin_scope_id' => 'company-1',
            'actor_type' => 'system',
            'ordering_key' => 'invoice-1',
            'ordering_seq' => 1,
            'revision' => 1,
            'payload_sha256' => 'jcs-sha256-v1:'.hash('sha256', '{}'),
            'payload' => [],
        ]);

        try {
            $_intent = $this->dispatcher($db)->recordEventEnvelope($event);
            self::fail('A billing journal reached the CRM document queue.');
        } catch (DomainProblem $e) {
            self::assertSame('aifina.unsupported_source_event', $e->errorCode);
        }
    }

    public function test_claim_quarantines_existing_billing_intents_and_preserves_document_delivery(): void
    {
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('transaction')->willReturnCallback(static fn (callable $work) => $work());
        $db->expects(self::exactly(3))->method('select')->willReturnCallback(
            static function (string $sql, array $params): array {
                if (str_contains($sql, 'aifina_claim_sync_intents_v1')) {
                    return [
                        ['id' => 'journal', 'source_event_type' => self::JOURNAL, 'fence_token' => 7, 'prior_delivery_state' => 'uncertain'],
                        ['id' => 'queued', 'source_event_type' => self::JOURNAL, 'fence_token' => 1, 'prior_delivery_state' => 'pending'],
                        ['id' => 'document', 'source_event_type' => 'core.finance.document_ready.v1', 'fence_token' => 4],
                    ];
                }
                self::assertStringContainsString('aifina_apply_fenced_outcome_v1', $sql);
                $expected = $params[0] === 'journal'
                    ? ['journal', 7, 'dead_letter', null, 'aifina.billing_export_uncertain']
                    : ['queued', 1, 'dead_letter', null, 'aifina.billing_export_retired'];
                self::assertSame($expected, array_slice($params, 0, 5));

                return [['affected_rows' => 1]];
            },
        );

        $claimed = $this->dispatcher($db)->claimBatchWithFence('account-1', 10);
        self::assertSame(['document'], array_column($claimed, 'id'));
    }

    public function test_account_62_pull_cannot_replay_or_silently_skip_a_billing_intent(): void
    {
        $db = $this->createMock(ConnectionInterface::class);
        $db->expects(self::once())->method('select')->willReturn([['source_event_type' => self::JOURNAL]]);

        try {
            $_batch = (new LegacyAiFinaExportFacade($db))->pullAccount62Batch('account-1', 'company-1', 0);
            self::fail('A retired journal was accepted for delivery.');
        } catch (DomainProblem $e) {
            self::assertSame('aifina.billing_export_retired', $e->errorCode);
        }
    }

    private function dispatcher(ConnectionInterface $db): AiFinaOutboxDispatcher
    {
        $gateway = new ProxymaSiblingGateway(static fn () => self::fail('Unexpected external call.'), 'test-only');

        return new AiFinaOutboxDispatcher($db, $gateway);
    }
}
