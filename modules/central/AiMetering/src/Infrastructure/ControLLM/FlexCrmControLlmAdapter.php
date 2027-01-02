<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Infrastructure\ControLLM;

use Closure;
use ControLLM\Contracts\Contracts\IssuerSignatureVerifier;
use ControLLM\Contracts\Contracts\QuotaDebitPort;
use ControLLM\Contracts\Contracts\RateCardRepository;
use ControLLM\Contracts\Contracts\ReceiptPolicy;
use ControLLM\Contracts\Contracts\UsageNormalizer;
use ControLLM\Tariffler\TarifflerScopeResolver;
use DateTimeImmutable;
use DateTimeZone;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AiMetering\Application\Services\ControLlmMeteringService;
use FlexCrm\Modules\AiMetering\Domain\Contracts\AiQuotaAccountRepository;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;
use stdClass;

/**
 * Live `ControLLM` + `ControLLM\Tariffler` adapter & PostgreSQL 19 `AiQuotaAccountRepository`
 * on `'control_plane'` (`ADR-N22`, `ADR-N33`, `S08`, `S21`).
 *
 * Binds:
 * - `ControLLM\Contracts\Contracts\{IssuerSignatureVerifier,QuotaDebitPort,RateCardRepository,ReceiptPolicy,UsageNormalizer}`
 * - `ControLLM\Tariffler\TarifflerScopeResolver`
 *
 * Persists `pack:ai_credits_1m` grants, 2-phase `reserve_v2 -> capture_v2/release_v2` reservations,
 * and `ai_usage_receipts` in `ai_metering.*` with `FORCE RLS`.
 *
 * @phpstan-import-type AiCreditBalanceRecord from AiQuotaAccountRepository
 * @phpstan-import-type AiCreditReservationRecord from AiQuotaAccountRepository
 */
final class FlexCrmControLlmAdapter implements AiQuotaAccountRepository
{
    /**
     * In-memory fallback ledger used ONLY when `$connection === null` in pure unit tests.
     *
     * @var array<string, array{granted_minor: int, reserved_minor: int, captured_minor: int, updated_at: string, grant_ops: array<string, true>}>
     */
    private array $memoryAccounts = [];

    /**
     * @var array<string, AiCreditReservationRecord>
     */
    private array $memoryReservations = [];

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface)|null $connection
     */
    public function __construct(
        private readonly ConnectionInterface|Closure|null $connection = null,
        private readonly ?IssuerSignatureVerifier $signatureVerifier = null,
        private readonly ?QuotaDebitPort $quotaDebitPort = null,
        private readonly ?RateCardRepository $rateCardRepository = null,
        private readonly ?ReceiptPolicy $receiptPolicy = null,
        private readonly ?UsageNormalizer $usageNormalizer = null,
        private readonly ?TarifflerScopeResolver $scopeResolver = null,
    ) {}

    public function getBalance(string $accountId): array
    {
        $db = $this->db();
        if ($db === null) {
            $acc = $this->memoryAccounts[$accountId] ?? [
                'granted_minor' => 0,
                'reserved_minor' => 0,
                'captured_minor' => 0,
                'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'grant_ops' => [],
            ];

            return [
                'account_id' => $accountId,
                'granted_minor' => $acc['granted_minor'],
                'reserved_minor' => $acc['reserved_minor'],
                'captured_minor' => $acc['captured_minor'],
                'available_minor' => $acc['granted_minor'] - $acc['reserved_minor'] - $acc['captured_minor'],
                'updated_at' => $acc['updated_at'],
            ];
        }

        $row = $db->selectOne(
            <<<'SQL'
            SELECT account_id, granted_minor, reserved_minor, captured_minor, updated_at
              FROM ai_metering.ai_credit_accounts
             WHERE account_id = CAST(? AS uuid)
            SQL,
            [$accountId],
            false,
        );

        if ($row === null) {
            return [
                'account_id' => $accountId,
                'granted_minor' => 0,
                'reserved_minor' => 0,
                'captured_minor' => 0,
                'available_minor' => 0,
                'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
        }

        return $this->hydrateBalance($row);
    }

    public function grantPackCredits(
        string $accountId,
        string $packSlotKey,
        int $creditsMinor,
        string $operationId,
        string $invoiceId,
    ): array {
        $nowSql = gmdate('Y-m-d\TH:i:s\Z');
        $db = $this->db();

        if ($db === null) {
            $acc = $this->memoryAccounts[$accountId] ?? [
                'granted_minor' => 0,
                'reserved_minor' => 0,
                'captured_minor' => 0,
                'updated_at' => $nowSql,
                'grant_ops' => [],
            ];
            if (!isset($acc['grant_ops'][$invoiceId])) {
                $acc['granted_minor'] += $creditsMinor;
                $acc['updated_at'] = $nowSql;
                $acc['grant_ops'][$invoiceId] = true;
                $this->memoryAccounts[$accountId] = $acc;
            }

            return $this->getBalance($accountId);
        }

        $row = $db->selectOne(
            <<<'SQL'
            WITH paid AS (
                UPDATE billing.billium_ar_invoices i
                   SET credits_granted_at = pg_catalog.clock_timestamp()
                 WHERE i.id = CAST(? AS uuid) AND i.account_id = CAST(? AS uuid)
                   AND i.status = 'settled' AND i.settled_at IS NOT NULL
                   AND i.billium_payment_digest IS NOT NULL AND i.credits_granted_at IS NULL
                   AND ? = 'pack:ai_credits_1m'
                   AND CAST(? AS bigint) = (
                       SELECT SUM((line->>'quantity')::bigint) * CAST(? AS bigint)
                       FROM pg_catalog.jsonb_array_elements(i.lines_json) AS line
                       WHERE line->>'slot_key' = 'pack:ai_credits_1m'
                         AND line->>'revenue_recognition' = 'upon_consumption'
                         AND (line->>'gross_minor')::bigint > 0
                   )
                RETURNING i.account_id, i.id
            )
            INSERT INTO ai_metering.ai_credit_accounts (
                account_id, granted_minor, reserved_minor, captured_minor,
                last_grant_operation_id, last_invoice_id, updated_at
            )
            SELECT account_id, CAST(? AS bigint), 0, 0, ?, id, CAST(? AS timestamptz) FROM paid
            ON CONFLICT (account_id) DO UPDATE
               SET granted_minor = ai_metering.ai_credit_accounts.granted_minor + EXCLUDED.granted_minor,
                   last_grant_operation_id = EXCLUDED.last_grant_operation_id,
                   last_invoice_id = EXCLUDED.last_invoice_id,
                   updated_at = EXCLUDED.updated_at
            RETURNING account_id, granted_minor, reserved_minor, captured_minor, updated_at
            SQL,
            [
                $invoiceId, $accountId, $packSlotKey, $creditsMinor, ControLlmMeteringService::CREDITS_PER_1M_PACK,
                $creditsMinor, $operationId, $nowSql,
            ],
            false,
        );

        if ($row === null) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'ai_metering.pack_not_payable',
                detail: 'This paid pack is unavailable, has different terms or was already granted.',
                httpStatusOverride: 409,
            );
        }

        return $this->hydrateBalance($row);
    }

    public function reserve(
        string $accountId,
        string $reservationId,
        string $operationId,
        string $modelId,
        int $creditsMinor,
        DateTimeImmutable $leaseExpiresAt,
    ): ?array {
        $nowSql = gmdate('Y-m-d\TH:i:s\Z');
        $leaseSql = $leaseExpiresAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $db = $this->db();

        if ($db === null) {
            foreach ($this->memoryReservations as $existing) {
                if ($existing['account_id'] === $accountId && $existing['operation_id'] === $operationId) {
                    return $existing;
                }
            }

            $balance = $this->getBalance($accountId);
            if ($balance['available_minor'] < $creditsMinor) {
                return null;
            }

            $acc = $this->memoryAccounts[$accountId];
            $acc['reserved_minor'] += $creditsMinor;
            $acc['updated_at'] = $nowSql;
            $this->memoryAccounts[$accountId] = $acc;

            $record = [
                'id' => $reservationId,
                'account_id' => $accountId,
                'operation_id' => $operationId,
                'model_id' => $modelId,
                'state' => 'reserved',
                'reserved_minor' => $creditsMinor,
                'captured_minor' => 0,
                'input_tokens' => 0,
                'output_tokens' => 0,
                'receipt_sha256' => null,
                'lease_expires_at' => $leaseSql,
                'updated_at' => $nowSql,
            ];
            $this->memoryReservations[$reservationId] = $record;

            return $record;
        }

        return $db->transaction(function (ConnectionInterface $tx) use (
            $accountId,
            $reservationId,
            $operationId,
            $modelId,
            $creditsMinor,
            $leaseSql,
            $nowSql,
        ): ?array {
            $existing = $tx->selectOne(
                <<<'SQL'
                SELECT *
                  FROM ai_metering.ai_credit_reservations
                 WHERE account_id = CAST(? AS uuid)
                   AND operation_id = ?
                SQL,
                [$accountId, $operationId],
                false,
            );
            if ($existing !== null) {
                return $this->hydrateReservation($existing);
            }

            $updatedAccount = $tx->selectOne(
                <<<'SQL'
                UPDATE ai_metering.ai_credit_accounts
                   SET reserved_minor = reserved_minor + ?,
                       updated_at = CAST(? AS timestamptz)
                 WHERE account_id = CAST(? AS uuid)
                   AND (granted_minor - reserved_minor - captured_minor) >= ?
                RETURNING account_id
                SQL,
                [$creditsMinor, $nowSql, $accountId, $creditsMinor],
                false,
            );

            if ($updatedAccount === null) {
                return null;
            }

            $inserted = $tx->selectOne(
                <<<'SQL'
                INSERT INTO ai_metering.ai_credit_reservations (
                    id,
                    account_id,
                    operation_id,
                    model_id,
                    state,
                    reserved_minor,
                    captured_minor,
                    input_tokens,
                    output_tokens,
                    receipt_sha256,
                    lease_expires_at,
                    updated_at
                ) VALUES (
                    CAST(? AS uuid),
                    CAST(? AS uuid),
                    ?,
                    ?,
                    'reserved',
                    ?,
                    0,
                    0,
                    0,
                    NULL,
                    CAST(? AS timestamptz),
                    CAST(? AS timestamptz)
                )
                RETURNING *
                SQL,
                [$reservationId, $accountId, $operationId, $modelId, $creditsMinor, $leaseSql, $nowSql],
                false,
            );

            if ($inserted === null) {
                throw new RuntimeException('Failed to insert AI credit reservation.');
            }

            return $this->hydrateReservation($inserted);
        });
    }

    public function capture(
        string $accountId,
        string $reservationId,
        string $operationId,
        int $capturedCreditsMinor,
        int $inputTokens,
        int $outputTokens,
        string $receiptSha256,
    ): array {
        $nowSql = gmdate('Y-m-d\TH:i:s\Z');
        $db = $this->db();

        if ($db === null) {
            $res = $this->memoryReservations[$reservationId] ?? null;
            if ($res === null || $res['account_id'] !== $accountId) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'ai_metering.reservation_unavailable',
                    detail: 'AI credit reservation not found.',
                    httpStatusOverride: 404,
                );
            }
            if ($res['state'] === 'captured') {
                return $res;
            }
            if ($res['state'] !== 'reserved' || $capturedCreditsMinor > $res['reserved_minor']) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'ai_metering.conflict',
                    detail: 'Reservation cannot be captured in its current state or exceeds reserved credits.',
                    httpStatusOverride: 409,
                );
            }

            $acc = $this->memoryAccounts[$accountId];
            $acc['reserved_minor'] -= $res['reserved_minor'];
            $acc['captured_minor'] += $capturedCreditsMinor;
            $acc['updated_at'] = $nowSql;
            $this->memoryAccounts[$accountId] = $acc;

            $res['state'] = 'captured';
            $res['captured_minor'] = $capturedCreditsMinor;
            $res['input_tokens'] = $inputTokens;
            $res['output_tokens'] = $outputTokens;
            $res['receipt_sha256'] = $receiptSha256;
            $res['updated_at'] = $nowSql;
            $this->memoryReservations[$reservationId] = $res;

            return $res;
        }

        return $db->transaction(function (ConnectionInterface $tx) use (
            $accountId,
            $reservationId,
            $operationId,
            $capturedCreditsMinor,
            $inputTokens,
            $outputTokens,
            $receiptSha256,
            $nowSql,
        ): array {
            $locked = $tx->selectOne(
                <<<'SQL'
                SELECT *
                  FROM ai_metering.ai_credit_reservations
                 WHERE id = CAST(? AS uuid)
                   AND account_id = CAST(? AS uuid)
                   FOR UPDATE
                SQL,
                [$reservationId, $accountId],
                false,
            );

            if ($locked === null) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'ai_metering.reservation_unavailable',
                    detail: 'AI credit reservation not found.',
                    httpStatusOverride: 404,
                );
            }

            $current = $this->hydrateReservation($locked);
            if ($current['state'] === 'captured') {
                return $current;
            }
            if ($current['state'] !== 'reserved' || $capturedCreditsMinor > $current['reserved_minor']) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'ai_metering.conflict',
                    detail: 'Reservation cannot be captured in its current state or exceeds reserved credits.',
                    httpStatusOverride: 409,
                );
            }

            $tx->statement(
                <<<'SQL'
                UPDATE ai_metering.ai_credit_accounts
                   SET reserved_minor = reserved_minor - ?,
                       captured_minor = captured_minor + ?,
                       updated_at = CAST(? AS timestamptz)
                 WHERE account_id = CAST(? AS uuid)
                SQL,
                [$current['reserved_minor'], $capturedCreditsMinor, $nowSql, $accountId],
            );

            $updated = $tx->selectOne(
                <<<'SQL'
                UPDATE ai_metering.ai_credit_reservations
                   SET state = 'captured',
                       captured_minor = ?,
                       input_tokens = ?,
                       output_tokens = ?,
                       receipt_sha256 = ?,
                       updated_at = CAST(? AS timestamptz)
                 WHERE id = CAST(? AS uuid)
                   AND account_id = CAST(? AS uuid)
                RETURNING *
                SQL,
                [$capturedCreditsMinor, $inputTokens, $outputTokens, $receiptSha256, $nowSql, $reservationId, $accountId],
                false,
            );

            $tx->statement(
                <<<'SQL'
                INSERT INTO ai_metering.ai_usage_receipts (
                    id,
                    account_id,
                    reservation_id,
                    operation_id,
                    receipt_sha256,
                    captured_minor,
                    payload_json,
                    recorded_at
                ) VALUES (
                    CAST(? AS uuid),
                    CAST(? AS uuid),
                    CAST(? AS uuid),
                    ?,
                    ?,
                    ?,
                    CAST(? AS jsonb),
                    CAST(? AS timestamptz)
                )
                ON CONFLICT (account_id, operation_id) DO NOTHING
                SQL,
                [
                    UuidV7::generate(),
                    $accountId,
                    $reservationId,
                    $operationId,
                    $receiptSha256,
                    $capturedCreditsMinor,
                    json_encode([
                        'input_tokens' => $inputTokens,
                        'output_tokens' => $outputTokens,
                        'captured_minor' => $capturedCreditsMinor,
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    $nowSql,
                ],
            );

            if ($updated === null) {
                throw new RuntimeException('Failed to capture AI credit reservation.');
            }

            return $this->hydrateReservation($updated);
        });
    }

    public function release(
        string $accountId,
        string $reservationId,
        string $operationId,
        string $reason = 'cancelled_no_effect',
    ): array {
        $nowSql = gmdate('Y-m-d\TH:i:s\Z');
        $db = $this->db();

        if ($db === null) {
            $res = $this->memoryReservations[$reservationId] ?? null;
            if ($res === null || $res['account_id'] !== $accountId) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'ai_metering.reservation_unavailable',
                    detail: 'AI credit reservation not found.',
                    httpStatusOverride: 404,
                );
            }
            if ($res['state'] === 'released') {
                return $res;
            }
            if ($res['state'] !== 'reserved') {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'ai_metering.conflict',
                    detail: sprintf('Cannot release reservation in state "%s" (%s / %s).', $res['state'], $operationId, $reason),
                    httpStatusOverride: 409,
                );
            }

            $acc = $this->memoryAccounts[$accountId];
            $acc['reserved_minor'] -= $res['reserved_minor'];
            $acc['updated_at'] = $nowSql;
            $this->memoryAccounts[$accountId] = $acc;

            $res['state'] = 'released';
            $res['updated_at'] = $nowSql;
            $this->memoryReservations[$reservationId] = $res;

            return $res;
        }

        return $db->transaction(function (ConnectionInterface $tx) use (
            $accountId,
            $reservationId,
            $operationId,
            $reason,
            $nowSql,
        ): array {
            $locked = $tx->selectOne(
                <<<'SQL'
                SELECT *
                  FROM ai_metering.ai_credit_reservations
                 WHERE id = CAST(? AS uuid)
                   AND account_id = CAST(? AS uuid)
                   FOR UPDATE
                SQL,
                [$reservationId, $accountId],
                false,
            );

            if ($locked === null) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'ai_metering.reservation_unavailable',
                    detail: 'AI credit reservation not found.',
                    httpStatusOverride: 404,
                );
            }

            $current = $this->hydrateReservation($locked);
            if ($current['state'] === 'released') {
                return $current;
            }
            if ($current['state'] !== 'reserved') {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'ai_metering.conflict',
                    detail: sprintf('Cannot release reservation in state "%s" (%s / %s).', $current['state'], $operationId, $reason),
                    httpStatusOverride: 409,
                );
            }

            $tx->statement(
                <<<'SQL'
                UPDATE ai_metering.ai_credit_accounts
                   SET reserved_minor = reserved_minor - ?,
                       updated_at = CAST(? AS timestamptz)
                 WHERE account_id = CAST(? AS uuid)
                SQL,
                [$current['reserved_minor'], $nowSql, $accountId],
            );

            $updated = $tx->selectOne(
                <<<'SQL'
                UPDATE ai_metering.ai_credit_reservations
                   SET state = 'released',
                       updated_at = CAST(? AS timestamptz)
                 WHERE id = CAST(? AS uuid)
                   AND account_id = CAST(? AS uuid)
                RETURNING *
                SQL,
                [$nowSql, $reservationId, $accountId],
                false,
            );

            if ($updated === null) {
                throw new RuntimeException('Failed to release AI credit reservation.');
            }

            return $this->hydrateReservation($updated);
        });
    }

    public function hasUnconsumedBalanceForRefund(string $accountId, int $requiredCreditsMinor): bool
    {
        if ($requiredCreditsMinor <= 0) {
            return true;
        }

        $balance = $this->getBalance($accountId);

        return $balance['available_minor'] >= $requiredCreditsMinor;
    }

    /**
     * Exposes wired live `ControLLM\*` SPI collaborators for contract diagnostics.
     *
     * @return array<string, object|null>
     */
    public function spiCollaborators(): array
    {
        return [
            'issuer_signature_verifier' => $this->signatureVerifier,
            'quota_debit_port' => $this->quotaDebitPort,
            'rate_card_repository' => $this->rateCardRepository,
            'receipt_policy' => $this->receiptPolicy,
            'usage_normalizer' => $this->usageNormalizer,
            'tariffler_scope_resolver' => $this->scopeResolver,
        ];
    }

    private function db(): ?ConnectionInterface
    {
        if ($this->connection === null) {
            return null;
        }

        return $this->connection instanceof Closure ? ($this->connection)() : $this->connection;
    }

    /**
     * @param stdClass|array<string,mixed> $raw
     * @return AiCreditBalanceRecord
     */
    private function hydrateBalance(stdClass|array $raw): array
    {
        /** @var array<string, mixed> $data */
        $data = is_array($raw) ? $raw : (array) $raw;
        $granted = (int) $data['granted_minor'];
        $reserved = (int) $data['reserved_minor'];
        $captured = (int) $data['captured_minor'];

        return [
            'account_id' => (string) $data['account_id'],
            'granted_minor' => $granted,
            'reserved_minor' => $reserved,
            'captured_minor' => $captured,
            'available_minor' => $granted - $reserved - $captured,
            'updated_at' => (string) $data['updated_at'],
        ];
    }

    /**
     * @param stdClass|array<string,mixed> $raw
     * @return AiCreditReservationRecord
     */
    private function hydrateReservation(stdClass|array $raw): array
    {
        /** @var array<string, mixed> $data */
        $data = is_array($raw) ? $raw : (array) $raw;

        return [
            'id' => (string) $data['id'],
            'account_id' => (string) $data['account_id'],
            'operation_id' => (string) $data['operation_id'],
            'model_id' => (string) $data['model_id'],
            'state' => (string) $data['state'],
            'reserved_minor' => (int) $data['reserved_minor'],
            'captured_minor' => (int) $data['captured_minor'],
            'input_tokens' => (int) $data['input_tokens'],
            'output_tokens' => (int) $data['output_tokens'],
            'receipt_sha256' => isset($data['receipt_sha256']) ? (string) $data['receipt_sha256'] : null,
            'lease_expires_at' => (string) $data['lease_expires_at'],
            'updated_at' => (string) $data['updated_at'],
        ];
    }
}
