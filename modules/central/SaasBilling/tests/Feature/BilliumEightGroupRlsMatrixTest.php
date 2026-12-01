<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Feature;

use Billium\Platform\Data\Migration\RoutingScope;
use BilliumRlsPolicies;
use BilliumRuntimeGrants;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/BilliumSchemaAndPrivilegeAuditTest.php';

#[Group('postgres')]
final class BilliumEightGroupRlsMatrixTest extends BilliumDatabaseTestCase
{
    private const array KEYS = ['installation_ref', 'seller_ref', 'environment', 'intent_owner_namespace'];
    private const string DIGEST = 'sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function test_eight_rls_groups_use_native_scope_and_children_inherit_their_parent_scope(): void
    {
        // The guarded test database owns these append-only fixtures for the lifetime of its run.
        $reference = 'p82-'.bin2hex(random_bytes(8));
        $native = [$reference, $reference, 'test', $reference];
        $filters = $this->owner()->transaction(
            fn ($owner): array => $this->seed($owner->getPdo(), $reference),
        );
        $pdo = $this->connect('cp_runtime');
        $pdo->beginTransaction();
        try {
            self::assertSame('cp_runtime', $pdo->query('SELECT session_user')->fetchColumn());
            self::assertSame('cp_runtime', $pdo->query('SELECT current_user')->fetchColumn());

            $this->scope($pdo, $native);
            $this->assertVisibility($pdo, $filters, ['A', 'B', 'C', 'D1', 'D2a', 'D2b', 'D3', 'reconciliation', 'D4']);

            $this->scope($pdo, ['foreign-installation', $reference, 'test', $reference]);
            $this->assertVisibility($pdo, $filters, ['B', 'D1', 'D3', 'D4']);
            $this->scope($pdo, ['', $reference, 'test', $reference]);
            $this->assertVisibility($pdo, $filters, ['B', 'D1', 'D3', 'D4']);
            $this->scope($pdo, [$reference, 'foreign-seller', 'test', $reference]);
            $this->assertVisibility($pdo, $filters, ['C', 'D4']);
            $this->scope($pdo, [$reference, $reference, 'live', $reference]);
            $this->assertVisibility($pdo, $filters, ['C', 'D1', 'D4']);
            $this->scope($pdo, [$reference, $reference, 'test', 'foreign-namespace']);
            $this->assertVisibility($pdo, $filters, ['A', 'B', 'C', 'D1', 'D2a', 'D3', 'reconciliation', 'D4']);

            $this->scope($pdo, ['', '', '', '']);
            $this->scope($pdo, $native, 'app.billium_');
            $this->assertVisibility($pdo, $filters, ['D4']);
        } finally {
            $pdo->rollBack();
        }
    }

    public function test_runtime_logins_cannot_write_ledger_or_global_control_tables(): void
    {
        foreach (BilliumRuntimeGrants::ROLES as $role) {
            $pdo = $this->connect($role);
            foreach ([...BilliumRuntimeGrants::LEDGER_TABLES, ...BilliumRlsPolicies::groups()['D4']] as $table) {
                $qualified = 'billing.'.$table;
                $column = $this->scalar($pdo, <<<'SQL'
                    SELECT pg_catalog.quote_ident(attname) FROM pg_catalog.pg_attribute
                     WHERE attrelid = ?::regclass AND attnum > 0 AND NOT attisdropped
                       AND attidentity = '' AND attgenerated = ''
                     ORDER BY attnum LIMIT 1
                    SQL, [$qualified]);
                self::assertIsString($column);
                $this->assertPermissionDenied($pdo, "INSERT INTO {$qualified} DEFAULT VALUES");
                $this->assertPermissionDenied($pdo, "UPDATE {$qualified} SET {$column} = {$column} WHERE false");
                $this->assertPermissionDenied($pdo, "DELETE FROM {$qualified} WHERE false");
                $this->assertPermissionDenied($pdo, "TRUNCATE TABLE {$qualified}");
            }
            $this->assertPermissionDenied($pdo, 'SELECT * FROM billing.billium_feed_bootstrap_pin_auth');
        }
    }

    private function assertVisibility(PDO $pdo, array $filters, array $expectedGroups): void
    {
        foreach ($filters as [$group, $table, $column, $value]) {
            $count = $this->scalar($pdo, "SELECT count(*) FROM billing.{$table} WHERE {$column} = ?", [$value]);
            self::assertSame(in_array($group, $expectedGroups, true) ? 1 : 0, $count, $table);
        }
    }

    private function assertPermissionDenied(PDO $pdo, string $sql): void
    {
        $pdo->beginTransaction();
        try {
            $pdo->exec($sql);
            self::fail('Unauthorized Billium statement was accepted.');
        } catch (PDOException $failure) {
            self::assertSame('42501', $failure->getCode(), $sql);
        } finally {
            $pdo->rollBack();
        }
    }

    private function scope(PDO $pdo, array $values, string $prefix = 'billium.'): void
    {
        foreach (array_combine(self::KEYS, $values) as $name => $value) {
            $this->scalar($pdo, 'SELECT pg_catalog.set_config(?, ?, true)', [$prefix.$name, $value]);
        }
    }

    private function seed(PDO $pdo, string $ref): array
    {
        $lease = 'sha256:'.hash('sha256', $ref);
        $route = (new RoutingScope($ref, 'test', $ref, $ref))->key();
        $source = json_encode(['installationRef' => $ref, 'sellerRef' => $ref, 'environment' => 'test'], JSON_THROW_ON_ERROR);
        $pdo->prepare("INSERT INTO billing.billium_feed_command_lease
            (lease_key, installation_ref, seller_ref, environment, lease_until) VALUES (?, ?, ?, 'test', clock_timestamp())")
            ->execute([$lease, $ref, $ref]);
        $pdo->prepare('INSERT INTO billing.billium_installation_state (installation_ref) VALUES (?)')->execute([$ref]);
        $pdo->prepare("INSERT INTO billing.billium_feed_subscription
            (subscription_ref, source_scope, selection_digest, selection) VALUES (?, ?, ?, '{}')")
            ->execute([$ref, $source, self::DIGEST]);
        $pdo->prepare("INSERT INTO billing.billium_authority_route (scope_key, executor_ref, routing_epoch) VALUES (?, 'execution', 1)")
            ->execute([$route]);
        $pdo->prepare(<<<'SQL'
            INSERT INTO billing.billium_rating_price_publication
                (seller_ref, environment, publication_key, price_ref, version, terms_digest, event_type, payload)
            VALUES (?, 'test', 'publication', 'price', 1, 'digest', 'rating.price_version.published.v1', '{}')
            SQL)->execute([$ref]);
        $price = $this->scalar($pdo, <<<'SQL'
            INSERT INTO billing.billium_rating_price_version
                (seller_ref, environment, publication_key, price_ref, version, strategy_id, strategy_version,
                 currency, currency_exponent, exponent_version, unit, quantity_scale, conversion_numerator,
                 conversion_denominator, billing_increment, increment_mode, fixed_amount, rounding_mode,
                 rounding_stage, rounding_policy_version, commitment_declared, terms, terms_digest)
            VALUES (?, 'test', 'publication', 'price', 1, 'fixed', 1, 'RUB', 2, 'v1', 'item', 0, 1, 1, 1,
                    'none', 100, 'half_even', 'after_tax', 'v1', true, '{}', 'digest')
            RETURNING id
            SQL, [$ref]);
        $pdo->prepare(<<<'SQL'
            INSERT INTO billing.billium_rating_commitment_term
                (price_version_id, seller_ref, billing_account_ref, component_ref, currency, period_ref,
                 minimum_minor, consumed_by_already_billed, applies_at)
            VALUES (?, ?, 'account', 'component', 'RUB', 'period', 1, true, 'period_final')
            SQL)->execute([$price, $ref]);
        $snapshot = $this->seedUsage($pdo, $ref);
        $run = $this->seedReconciliation($pdo, $ref);
        $watermark = $this->scalar($pdo, 'SELECT id FROM billing.billium_outbox_watermark WHERE id = 1');

        return [
            ['A', 'billium_feed_command_lease', 'lease_key', $lease],
            ['B', 'billium_rating_price_publication', 'seller_ref', $ref],
            ['C', 'billium_installation_state', 'installation_ref', $ref],
            ['D1', 'billium_rating_commitment_term', 'price_version_id', $price],
            ['D2a', 'billium_feed_subscription', 'subscription_ref', $ref],
            ['D2b', 'billium_authority_route', 'scope_key', $route],
            ['D3', 'billium_usage_aggregate_member', 'snapshot_id', $snapshot],
            ['D3', 'billium_usage_aggregate_distinct_member', 'snapshot_id', $snapshot],
            ['D3', 'billium_usage_aggregate_reproducibility_event', 'snapshot_id', $snapshot],
            ['reconciliation', 'billium_execution_recon_binding', 'run_id', $run],
            ['reconciliation', 'billium_execution_recon_page', 'run_id', $run],
            ['reconciliation', 'billium_execution_recon_item', 'run_id', $run],
            ['D4', 'billium_outbox_watermark', 'id', $watermark],
        ];
    }

    private function seedReconciliation(PDO $pdo, string $ref): int
    {
        $run = $this->scalar($pdo, <<<'SQL'
            INSERT INTO billing.billium_execution_reconciliation_run
                (installation_ref, seller_ref, environment, run_ref, merchant_account_ref,
                 recovery_horizon, state, unresolved, started_at)
            VALUES (?, ?, 'test', 'reconciliation', 'merchant', now(), 'running', '[]', now())
            RETURNING id
            SQL, [$ref, $ref]);
        $pdo->prepare(<<<'SQL'
            INSERT INTO billing.billium_execution_recon_binding
                (run_id, owner_namespace, source_authority, revision_ref, credential_version_ref,
                 provider_id, currency, through_at, workflow)
            VALUES (?, ?, 'standalone-billium', 'revision', 'credential', 'provider', 'RUB', now(), 'inventory')
            SQL)->execute([$run, $ref]);
        $pdo->prepare(<<<'SQL'
            INSERT INTO billing.billium_execution_recon_page
                (run_id, page_no, report_ref, credential_version_ref, source_digest, items_digest, item_count)
            VALUES (?, 1, 'report', 'credential', ?, ?, 1)
            SQL)->execute([$run, self::DIGEST, self::DIGEST]);
        $pdo->prepare(<<<'SQL'
            INSERT INTO billing.billium_execution_recon_item
                (run_id, page_no, item_no, fact_ref, evidence_ref, work_ref, kind, source_digest,
                 comparison_basis, observed, disposition)
            VALUES (?, 1, 0, 'fact', 'evidence', 'work', 'charge', ?,
                    '{"status":"matched"}', '{"amount":100}', 'matched')
            SQL)->execute([$run, self::DIGEST]);

        return $run;
    }

    private function seedUsage(PDO $pdo, string $ref): int
    {
        $pdo->prepare(<<<'SQL'
            INSERT INTO billing.billium_usage_stream
                (seller_ref, environment, commercial_basis_ref, mode, normalization_ref)
            VALUES (?, 'test', 'basis', 'gross_usage', 'normalization')
            SQL)->execute([$ref]);
        $pdo->prepare(<<<'SQL'
            INSERT INTO billing.billium_usage_metric
                (seller_ref, environment, metric_ref, metric_version, digest, unit, model, commercial_basis_ref, mode, body)
            VALUES (?, 'test', 'metric', 'v1', ?, 'item', 'exact_distinct', 'basis', 'gross_usage',
                    '{"model":{"id":"exact_distinct"}}')
            SQL)->execute([$ref, self::DIGEST]);
        $pdo->prepare(<<<'SQL'
            INSERT INTO billing.billium_usage_source_finality_contract
                (seller_ref, environment, contract_ref, version, required_sources, late_grace_micros,
                 post_final_policy, reopen_allowed, contract_digest)
            VALUES (?, 'test', 'finality', 1, '["source"]', 0, 'reject', false, 'digest')
            SQL)->execute([$ref]);
        $pdo->prepare(<<<'SQL'
            INSERT INTO billing.billium_usage_aggregation_policy
                (seller_ref, environment, metric_ref, metric_version, metric_definition_digest, semantics,
                 algorithm_id, algorithm_version, missing_initial, carry_forward, quantity_scale,
                 rounding_mode, allow_negative, finality_contract_ref, finality_contract_version,
                 identity_key_version, identity_namespace, cross_source_identity_policy)
            VALUES (?, 'test', 'metric', 'v1', ?, 'distinct_exact', 'distinct_exact_union', 1, 'refuse', false,
                    0, 'half_even', false, 'finality', 1, 'v1', 'namespace', 'shared')
            SQL)->execute([$ref, self::DIGEST]);
        $snapshot = $this->scalar($pdo, <<<'SQL'
            INSERT INTO billing.billium_usage_aggregate_snapshot
                (snapshot_ref, snapshot_digest, seller_ref, environment, metric_ref, metric_version,
                 group_hash, group_key, series_key, window_start_micros, window_end_micros, snapshot_revision,
                 algorithm_id, algorithm_version, quantity, quantity_scale, distinct_count, member_set_digest,
                 finality_contract_ref, finality_contract_version, completeness_frontier, completeness_frontier_digest,
                 reduction_evidence, ingest_frontier_seq)
            VALUES (?, ?, ?, 'test', 'metric', 'v1', 'group', '{}', 'series', 1, 2, 1, 'distinct_exact_union', 1,
                    1, 0, 1, 'member-set', 'finality', 1, '{}', 'frontier', '{}', 1)
            RETURNING id
            SQL, [$ref, $ref, $ref]);
        $pdo->prepare(<<<'SQL'
            INSERT INTO billing.billium_usage_aggregate_member
                (snapshot_id, fact_id, fact_revision, fact_digest, source_ref, observed_at_micros, quantity_unscaled)
            VALUES (?, 'fact', 1, 'fact-digest', 'source', 1, 1)
            SQL)->execute([$snapshot]);
        $pdo->prepare(<<<'SQL'
            INSERT INTO billing.billium_usage_aggregate_distinct_member
                (snapshot_id, member_id, identity_key_version, identity_namespace, contributing_fact_id)
            VALUES (?, ?, 'v1', 'namespace', 'fact')
            SQL)->execute([$snapshot, str_repeat('a', 64)]);
        $pdo->prepare("INSERT INTO billing.billium_usage_aggregate_reproducibility_event
            (snapshot_id, reproducibility) VALUES (?, 'erased')")->execute([$snapshot]);

        return $snapshot;
    }

    private function scalar(PDO $pdo, string $sql, array $bindings = []): mixed
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($bindings);

        return $statement->fetchColumn();
    }
}
