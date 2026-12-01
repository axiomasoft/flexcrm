<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Feature;

use BilliumRuntimeGrants;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/BilliumSchemaAndPrivilegeAuditTest.php';

#[Group('postgres')]
final class BilliumLedgerRoutinesTest extends BilliumDatabaseTestCase
{
    private array $called = [];

    #[DataProvider('runtimeRoles')]
    public function test_all_ledger_routines_succeed_as_the_runtime_role(string $role): void
    {
        $pdo = $this->connect($role);
        $reference = 'p82-'.bin2hex(random_bytes(8));
        $scope = [$reference, $reference, 'test', 'account', 'RUB'];

        $pdo->beginTransaction();
        try {
            foreach (array_combine(['installation_ref', 'seller_ref', 'environment'], array_slice($scope, 0, 3)) as $key => $value) {
                $this->scalar($pdo, 'SELECT pg_catalog.set_config(?, ?, true)', ['billium.'.$key, $value]);
            }
            $obligation = $this->exerciseObligationAndCredit($pdo, $scope);
            $this->exerciseInvoices($pdo, $scope, $obligation);
            $this->exercisePaymentAndRefund($pdo, $scope, $obligation);

            self::assertEqualsCanonicalizing(BilliumRuntimeGrants::ROUTINES, array_keys($this->called));
        } finally {
            $pdo->rollBack();
        }
    }

    public static function runtimeRoles(): iterable
    {
        foreach (BilliumRuntimeGrants::ROLES as $role) {
            yield $role => [$role];
        }
    }

    private function exerciseObligationAndCredit(PDO $pdo, array $scope): int
    {
        $this->receipt($pdo, 'record_obligation', [
            ...$scope, 'obligation', 'basis', 'customer', 'component', 200, self::digest('terms'), 'price', 'tax',
            null, null, null, null, null, self::digest('obligation'),
        ]);
        $obligation = $this->id($pdo, 'obligation', 'obligation_ref', 'obligation');
        $this->assertLocked($pdo, 'obligation', $obligation, $scope);
        $this->receipt($pdo, 'adjust_obligation', [...$scope, 'adjustment', $obligation, 10, 'correction', self::digest('adjustment')]);
        $this->receipt($pdo, 'amend_obligation_due_policy', [
            ...array_slice($scope, 0, 4), $obligation, '2026-12-30T00:00:00Z', 'v2', 'policy',
            self::digest('policy'), '2026-12-31T00:00:00Z', 'due-policy', self::digest('due-policy'),
        ]);
        $this->receipt($pdo, 'record_customer_credit', [...$scope, 'credit', 'credit-source', 20, self::digest('credit')]);
        $credit = $this->id($pdo, 'customer_credit', 'credit_ref', 'credit');
        $this->assertLocked($pdo, 'customer_credit', $credit, $scope);
        $this->receipt($pdo, 'allocate', [
            ...$scope, $obligation, null, $credit, null, 20, null, 'customer_credit', 'pro_rata_open/1',
            'credit-allocation', self::digest('credit-allocation'),
        ]);
        $allocation = $this->id($pdo, 'allocation', 'receipt_ref', 'credit-allocation');
        self::assertSame('20', $this->receipt($pdo, 'reverse_allocation', [
            ...$scope, $allocation, 'reverse-credit', 0, 'correction', self::digest('reverse-credit'),
        ])['reversed_minor']);

        $this->receipt($pdo, 'declare_settlement_intent', [
            ...$scope, 'no-effect-intent', 'pro_rata_open/1', '{'.$obligation.'}', self::digest('no-effect-intent'),
        ]);
        $intent = $this->id($pdo, 'settlement_intent', 'business_intent_ref', 'no-effect-intent');
        $this->assertLocked($pdo, 'settlement_intent', $intent, $scope);
        self::assertSame('closure', $this->receipt($pdo, 'close_settlement_intent_no_effect', [
            ...$scope, $intent, 'closure', 1, 'step', 'not_dispatched', self::digest('proof'), 'evidence',
            'cancelled', 'intent-closure',
        ])['closure_ref']);

        return $obligation;
    }

    private function exerciseInvoices(PDO $pdo, array $scope, int $obligation): void
    {
        $lines = json_encode([['obligation_id' => $obligation, 'tax_minor' => 0]], JSON_THROW_ON_ERROR);
        $this->receipt($pdo, 'create_invoice', [...$scope, 'draft', 'customer', '{}', $lines, self::digest('draft')]);
        $draft = $this->id($pdo, 'invoice', 'invoice_ref', 'draft');
        $this->assertLocked($pdo, 'invoice', $draft, $scope);
        $this->receipt($pdo, 'update_invoice_metadata', [...$scope, $draft, 'metadata', '{"note":"reviewed"}', self::digest('metadata')]);
        self::assertSame('discarded', $this->receipt($pdo, 'close_invoice', [
            ...$scope, $draft, 'discarded', 'replacement', self::digest('close'),
        ])['status']);

        $this->receipt($pdo, 'create_invoice', [...$scope, 'invoice', 'customer', '{}', $lines, self::digest('invoice')]);
        $invoice = $this->id($pdo, 'invoice', 'invoice_ref', 'invoice');
        self::assertSame('issued', $this->receipt($pdo, 'issue_invoice', [...$scope, $invoice, null, self::digest('issue')])['status']);
        $credits = json_encode([['obligation_id' => $obligation, 'amount_minor' => 10]], JSON_THROW_ON_ERROR);
        self::assertSame('credit-note', $this->receipt($pdo, 'issue_credit_note', [
            ...$scope, $invoice, 'credit-note', 'open_only', $credits, 'correction', null, self::digest('credit-note'),
        ])['credit_note_ref']);
        self::assertSame('uncollectible', $this->receipt($pdo, 'mark_invoice_uncollectible', [
            ...$scope, $invoice, 'uncollectible', 'operator', self::digest('uncollectible'),
        ])['status']);
    }

    private function exercisePaymentAndRefund(PDO $pdo, array $scope, int $obligation): void
    {
        [$installation, $seller, $environment] = $scope;
        $observationScope = [$installation, $seller, $environment, 'standalone-billium'];
        $ownership = [...$observationScope, 'merchant', 'charge', 'charge', 'owner', '{}'];
        self::assertSame('accepted', $this->call($pdo, 'claim_observation_owner', $ownership));

        $charge = $this->recordObservation($pdo, $observationScope, 'charge', null, 1, 100, 0);
        self::assertSame('proven', $this->call($pdo, 'prove_observation_revision', [...$ownership, self::digest('owner-proof')]));
        self::assertSame('100', $this->receipt($pdo, 'project_payment', [
            ...$scope, $charge, 1, 'charge', null, 'assign', '[]', null, 'charge-1', self::digest('charge-1'),
        ])['spendable_minor']);
        $payment = $this->id($pdo, 'payment', 'payment_ref', 'charge');
        $this->assertLocked($pdo, 'payment', $payment, $scope);
        $this->receipt($pdo, 'allocate', [
            ...$scope, $obligation, $payment, null, null, 100, null, 'payment', 'pro_rata_open/1',
            'payment-allocation', self::digest('payment-allocation'),
        ]);

        $refund = $this->recordObservation($pdo, $observationScope, 'refund', 'charge', 1, 50, 0);
        $park = $this->receipt($pdo, 'park_observation', [
            $installation, $seller, $environment, $refund, 1, null, 'original_charge', 'charge',
        ])['park_id'];
        self::assertSame('refund_detail', $this->receipt($pdo, 'record_refund_detail', [
            $installation, $seller, $environment, $refund, 1, $payment, 'refund-detail', self::digest('refund-1'), null,
        ])['mode']);
        self::assertSame(1, $this->receipt($pdo, 'release_observation_park', [$seller, $environment, $park, null, 'applied'])['released']);

        $this->recordObservation($pdo, $observationScope, 'charge', null, 2, 100, 50);
        self::assertTrue($this->receipt($pdo, 'project_payment', [
            ...$scope, $charge, 2, 'charge', null, 'assign', '[]', null, 'charge-2', self::digest('charge-2'),
        ])['reallocation_required']);
        self::assertSame('50', $this->receipt($pdo, 'reallocate_payment', [
            $installation, $seller, $environment, $payment, 'reallocation', 'reversal', 'refund/1', self::digest('reallocation'),
        ])['excess_minor']);
        self::assertSame([], $this->receipt($pdo, 'reconcile_refund_basis', [
            $installation, $seller, $environment, $payment, 2, self::digest('comparison'), 1, 50, 50, 'evidence',
        ])['resolved']);
    }

    private function recordObservation(PDO $pdo, array $scope, string $kind, ?string $original, int $revision, int $captured, int $refunded): int
    {
        $receipt = $this->receipt($pdo, 'record_observation', [
            ...$scope, 'lineage', $kind, $kind, $original, $revision, self::digest($kind.'-'.$revision), 'succeeded',
            'RUB', $captured, $captured, $captured, $refunded, 'merchant', 'evidence', '{}',
        ]);
        self::assertSame($revision === 1 ? 'new' : 'advanced', $receipt['disposition']);

        return $receipt['observed_id'];
    }

    private function assertLocked(PDO $pdo, string $table, int $id, array $scope): void
    {
        self::assertSame($id, $this->call($pdo, 'lock_'.$table, ['{'.$id.'}', $scope[1], $scope[2], 'true']));
    }

    private function id(PDO $pdo, string $table, string $column, string $reference): int
    {
        $id = $this->scalar($pdo, "SELECT id FROM billing.billium_{$table} WHERE {$column} = ?", [$reference]);
        self::assertIsInt($id);

        return $id;
    }

    private function receipt(PDO $pdo, string $routine, array $arguments): array
    {
        $receipt = json_decode($this->call($pdo, $routine, $arguments), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($receipt['replayed'], $routine);
        self::assertIsArray($receipt['body'], $routine);

        return $receipt['body'];
    }

    private function call(PDO $pdo, string $routine, array $arguments): mixed
    {
        $name = 'billium_'.$routine;
        self::assertContains($name, BilliumRuntimeGrants::ROUTINES);
        $parameters = implode(', ', array_fill(0, count($arguments), '?'));
        $result = $this->scalar($pdo, "SELECT billing.{$name}({$parameters})", $arguments);
        $this->called[$name] = true;

        return $result;
    }

    private function scalar(PDO $pdo, string $sql, array $arguments): mixed
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($arguments);

        return $statement->fetchColumn();
    }

    private static function digest(string $input): string
    {
        return 'sha256:'.hash('sha256', $input);
    }
}
