<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Persistence;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\Billing\Domain\Contracts\PricingQuoteRepository;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;
use stdClass;

/**
 * PostgreSQL 19 repository for `entitlements.cp_pricing_quotes` on `'control_plane'` (`ADR-N22`, `S08`, `S21`).
 *
 * Enforces single-statement atomic `consumeAtomically()` (`WHERE status = 'locked' AND expires_at > $now
 * AND quote_jcs_hash = $hash AND base_revision_id IS NOT DISTINCT FROM $currentRev RETURNING *`).
 *
 * @phpstan-import-type PricingQuoteRecord from PricingQuoteRepository
 */
final readonly class PgPricingQuoteRepository implements PricingQuoteRepository
{
    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $connection
     */
    public function __construct(
        private ConnectionInterface|Closure $connection,
        private ?StateMachineSqlGuard $stateGuard = null,
    ) {}

    public function lockQuote(array $quote): array
    {
        $db = $this->db();

        $payloadJson = json_encode($quote['payload'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $requestJson = json_encode($quote['request_payload'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $breakdownJson = json_encode($quote['breakdown_payload'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $row = $db->selectOne(
            <<<'SQL'
            INSERT INTO entitlements.cp_pricing_quotes (
                id,
                account_id,
                catalog_version_id,
                base_revision_id,
                quote_jcs_hash,
                currency,
                billing_cycle,
                tax_regime,
                status,
                proration_anchor_at,
                effective_at,
                subtotal_net_minor,
                discount_minor,
                proration_net_minor,
                total_net_minor,
                vat_minor,
                total_vat_minor,
                total_gross_minor,
                total_payable_minor,
                payload,
                request_payload,
                breakdown_payload,
                expires_at,
                consumed_at,
                consumed_invoice_id
            ) VALUES (
                CAST(? AS uuid),
                CAST(? AS uuid),
                CAST(? AS uuid),
                CAST(? AS uuid),
                ?,
                ?,
                ?,
                ?,
                'locked',
                CAST(? AS timestamptz),
                CAST(? AS timestamptz),
                ?,
                ?,
                ?,
                ?,
                ?,
                ?,
                ?,
                ?,
                CAST(? AS jsonb),
                CAST(? AS jsonb),
                CAST(? AS jsonb),
                CAST(? AS timestamptz),
                NULL,
                NULL
            )
            RETURNING *
            SQL,
            [
                (string) $quote['id'],
                (string) $quote['account_id'],
                $quote['catalog_version_id'] ?? null,
                $quote['base_revision_id'] ?? null,
                (string) $quote['quote_jcs_hash'],
                (string) ($quote['currency'] ?? 'RUB'),
                (string) ($quote['billing_cycle'] ?? 'monthly'),
                (string) ($quote['tax_regime'] ?? 'vat_22'),
                $quote['proration_anchor_at'] ?? null,
                (string) $quote['effective_at'],
                (int) ($quote['subtotal_net_minor'] ?? 0),
                (int) ($quote['discount_minor'] ?? 0),
                (int) ($quote['proration_net_minor'] ?? 0),
                (int) $quote['total_net_minor'],
                (int) ($quote['vat_minor'] ?? $quote['total_vat_minor'] ?? 0),
                (int) $quote['total_vat_minor'],
                (int) $quote['total_gross_minor'],
                (int) ($quote['total_payable_minor'] ?? $quote['total_gross_minor']),
                $payloadJson,
                $requestJson,
                $breakdownJson,
                (string) $quote['expires_at'],
            ],
            false,
        );

        if ($row === null) {
            throw new RuntimeException('Failed to insert locked pricing quote into entitlements.cp_pricing_quotes.');
        }

        return $this->hydrateRow($row);
    }

    public function findById(string $accountId, string $quoteId): ?array
    {
        $row = $this->db()->selectOne(
            <<<'SQL'
            SELECT *
              FROM entitlements.cp_pricing_quotes
             WHERE id = CAST(? AS uuid)
               AND account_id = CAST(? AS uuid)
            SQL,
            [$quoteId, $accountId],
            false,
        );

        return $row === null ? null : $this->hydrateRow($row);
    }

    public function consumeAtomically(
        string $accountId,
        string $quoteId,
        string $expectedJcsHash,
        ?string $currentBaseRevisionId,
        DateTimeImmutable $now,
        ?string $consumedInvoiceId = null,
    ): ?array {
        $nowSql = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        $db = $this->db();

        $row = $this->runStatusTransition(
            $db,
            static fn () => $db->selectOne(
                <<<'SQL'
                UPDATE entitlements.cp_pricing_quotes
                   SET status = 'consumed',
                       consumed_at = CAST(? AS timestamptz),
                       consumed_invoice_id = COALESCE(CAST(? AS uuid), consumed_invoice_id)
                 WHERE id = CAST(? AS uuid)
                   AND account_id = CAST(? AS uuid)
                   AND status = 'locked'
                   AND expires_at > CAST(? AS timestamptz)
                   AND quote_jcs_hash = ?
                   AND base_revision_id IS NOT DISTINCT FROM CAST(? AS uuid)
                RETURNING *
                SQL,
                [
                    $nowSql,
                    $consumedInvoiceId,
                    $quoteId,
                    $accountId,
                    $nowSql,
                    $expectedJcsHash,
                    $currentBaseRevisionId,
                ],
                false,
            ),
        );

        return $row === null ? null : $this->hydrateRow($row);
    }

    public function voidQuote(string $accountId, string $quoteId): void
    {
        $db = $this->db();

        $this->runStatusTransition(
            $db,
            static fn (): int => $db->update(
                <<<'SQL'
                UPDATE entitlements.cp_pricing_quotes
                   SET status = 'voided'
                 WHERE id = CAST(? AS uuid)
                   AND account_id = CAST(? AS uuid)
                   AND status = 'locked'
                SQL,
                [$quoteId, $accountId],
            ),
        );
    }

    /**
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     * @return TReturn
     */
    private function runStatusTransition(ConnectionInterface $db, callable $callback): mixed
    {
        if ($this->stateGuard === null) {
            return $callback();
        }

        return $this->stateGuard->runGuarded(
            'billing.pricing_quote',
            ['entitlements.cp_pricing_quotes'],
            $callback,
            $db,
        );
    }

    private function db(): ConnectionInterface
    {
        return $this->connection instanceof Closure ? ($this->connection)() : $this->connection;
    }

    /**
     * @return PricingQuoteRecord
     */
    private function hydrateRow(stdClass|array $raw): array
    {
        /** @var array<string, mixed> $data */
        $data = is_array($raw) ? $raw : (array) $raw;

        /** @var array<string, mixed> $payload */
        $payload = is_string($data['payload'] ?? null)
            ? json_decode($data['payload'], true, 512, JSON_THROW_ON_ERROR)
            : (is_array($data['payload'] ?? null) ? $data['payload'] : []);

        /** @var array<string, mixed> $requestPayload */
        $requestPayload = is_string($data['request_payload'] ?? null)
            ? json_decode($data['request_payload'], true, 512, JSON_THROW_ON_ERROR)
            : (is_array($data['request_payload'] ?? null) ? $data['request_payload'] : []);

        /** @var array<string, mixed> $breakdownPayload */
        $breakdownPayload = is_string($data['breakdown_payload'] ?? null)
            ? json_decode($data['breakdown_payload'], true, 512, JSON_THROW_ON_ERROR)
            : (is_array($data['breakdown_payload'] ?? null) ? $data['breakdown_payload'] : []);

        return [
            'id' => (string) $data['id'],
            'account_id' => (string) $data['account_id'],
            'catalog_version_id' => isset($data['catalog_version_id']) ? (string) $data['catalog_version_id'] : null,
            'base_revision_id' => isset($data['base_revision_id']) ? (string) $data['base_revision_id'] : null,
            'quote_jcs_hash' => (string) $data['quote_jcs_hash'],
            'currency' => trim((string) $data['currency']),
            'billing_cycle' => (string) $data['billing_cycle'],
            'tax_regime' => (string) $data['tax_regime'],
            'status' => (string) $data['status'],
            'proration_anchor_at' => isset($data['proration_anchor_at']) ? (string) $data['proration_anchor_at'] : null,
            'effective_at' => (string) $data['effective_at'],
            'subtotal_net_minor' => (int) $data['subtotal_net_minor'],
            'discount_minor' => (int) $data['discount_minor'],
            'proration_net_minor' => (int) $data['proration_net_minor'],
            'total_net_minor' => (int) $data['total_net_minor'],
            'vat_minor' => (int) $data['vat_minor'],
            'total_vat_minor' => (int) $data['total_vat_minor'],
            'total_gross_minor' => (int) $data['total_gross_minor'],
            'total_payable_minor' => (int) $data['total_payable_minor'],
            'payload' => $payload,
            'request_payload' => $requestPayload,
            'breakdown_payload' => $breakdownPayload,
            'expires_at' => (string) $data['expires_at'],
            'consumed_at' => isset($data['consumed_at']) ? (string) $data['consumed_at'] : null,
            'consumed_invoice_id' => isset($data['consumed_invoice_id']) ? (string) $data['consumed_invoice_id'] : null,
            'created_at' => (string) $data['created_at'],
        ];
    }
}
