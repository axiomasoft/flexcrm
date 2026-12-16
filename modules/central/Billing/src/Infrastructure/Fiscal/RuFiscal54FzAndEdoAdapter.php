<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Fiscal;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Billing\Domain\Tax\Ffd12VatTagMapper;
use FlexCrm\Modules\Billing\Domain\Tax\RuVatCalculator;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteBreakdown;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TaxRegime;
use Illuminate\Database\ConnectionInterface;

/**
 * Russian Federation 54-ФЗ (ФФД 1.2) KKT fiscalization and ЭДО УПД 5.03 (`970@`) / УКД 5.02 (`29@`) adapter
 * (`ADR-N22`, `S04`, `S05`).
 *
 * Rules:
 * - B2B bank wire (`buyerKind = 'b2b'`, `paymentMethod = 'bank_wire'`): KKT exempt (`null` receipt);
 *   emits ЭДО УПД 5.03 (`970@`, status `1` when VAT > 0, status `2` when VAT == 0).
 * - Card / SBP (`card` / `sbp`): emits two-stage 54-ФЗ ФФД 1.2 receipts (`Предоплата 100%` tag `1214 = 1` +
 *   closing `Полный расчёт` tag `1214 = 4` with advance offset tag `1215`).
 * - Negative mid-cycle proration credit (`totalGross < 0` -> internal credit balance): KKT exempt (`null` receipt);
 *   emits ЭДО УКД 5.02 (`29@`).
 * - `Возврат прихода` (`tag 1054 = 2`) is strictly gated on BOTH `entitlements.trf_grant_freezes` (`state = 'frozen'`)
 *   AND `ControLLM` unconsumed balance verification (`409 billing.refund_preconditions_unmet`).
 */
final readonly class RuFiscal54FzAndEdoAdapter
{
    public const string UPD_503_FORMAT = '5.03';
    public const string UPD_503_ORDER_CODE = '970@';
    public const string UPD_503_KND = '1115131';

    public const string UKD_502_FORMAT = '5.02';
    public const string UKD_502_ORDER_CODE = '29@';
    public const string UKD_502_KND = '1115133';

    private Ffd12ReceiptPayloadBuilder $receiptBuilder;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface)|null $connection
     * @param ?Closure(string, string, string): bool $grantFreezeCheck `(accountId, grantId, refundCommandId) => bool`
     * @param ?Closure(string, int): bool $controLlmBalanceCheck `(accountId, requiredCreditsMinor) => bool`
     */
    public function __construct(
        private ConnectionInterface|Closure|null $connection = null,
        ?Ffd12ReceiptPayloadBuilder $receiptBuilder = null,
        private ?Closure $grantFreezeCheck = null,
        private ?Closure $controLlmBalanceCheck = null,
    ) {
        $this->receiptBuilder = $receiptBuilder ?? new Ffd12ReceiptPayloadBuilder(
            new Ffd12VatTagMapper(),
            new RuVatCalculator(),
        );
    }

    /**
     * Builds the statutory 54-ФЗ KKT receipts (if applicable) and ЭДО УПД 5.03 / УКД 5.02 envelope for a quote settlement.
     *
     * @return array{
     *     kkt_prepayment_receipt: ?array<string|int, mixed>,
     *     kkt_closing_receipt: ?array<string|int, mixed>,
     *     edo_document: array<string, mixed>
     * }
     */
    #[\NoDiscard]
    public function buildSettlementDocuments(
        TariffQuoteBreakdown $breakdown,
        string $invoiceId,
        string $buyerKind,
        string $paymentMethod,
        ?DateTimeImmutable $issuedAt = null,
    ): array {
        $now = ($issuedAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $grossMinor = $breakdown->totalGross->toInt();
        $vatMinor = $breakdown->totalVat->toInt();
        $netMinor = $breakdown->totalNet->toInt();

        // Negative proration credit -> internal credit balance, UKD 5.02, zero KKT receipt
        if ($grossMinor < 0) {
            return [
                'kkt_prepayment_receipt' => null,
                'kkt_closing_receipt' => null,
                'edo_document' => $this->buildUkd502Envelope(
                    invoiceId: $invoiceId,
                    accountId: $breakdown->accountId,
                    deltaNetMinor: $netMinor,
                    deltaVatMinor: $vatMinor,
                    deltaGrossMinor: $grossMinor,
                    issuedAt: $now,
                ),
            ];
        }

        $updStatus = $vatMinor > 0 ? 1 : 2;
        $edoDocument = $this->buildUpd503Envelope(
            invoiceId: $invoiceId,
            accountId: $breakdown->accountId,
            updStatus: $updStatus,
            netMinor: $netMinor,
            vatMinor: $vatMinor,
            grossMinor: $grossMinor,
            issuedAt: $now,
        );

        // B2B bank wire or zero-total -> KKT exempt
        if ($grossMinor === 0 || ($buyerKind === 'b2b' && $paymentMethod === 'bank_wire')) {
            return [
                'kkt_prepayment_receipt' => null,
                'kkt_closing_receipt' => null,
                'edo_document' => $edoDocument,
            ];
        }

        // Card / SBP -> Prepayment 100% (tag 1214 = 1) + Closing Full Settlement (tag 1214 = 4, tag 1215 = advance)
        $ffdItems = [];
        foreach ($breakdown->lines as $line) {
            if ($line->gross->toInt() <= 0) {
                continue;
            }
            $ffdItems[] = [
                'name' => substr($line->slotKey, 0, 128),
                'grossMinor' => $line->gross->toInt(),
                'vatMinor' => $line->vat->toInt(),
                'vatBps' => $line->taxRegime->vatRateBps(),
                'taxPoint' => $now->format('Y-m-d\TH:i:s\Z'),
                'subject' => $line->taxCategory === TaxRegime::CATEGORY_SOFTWARE_LICENSE
                    ? 'intellectual_property'
                    : 'service',
            ];
        }

        $prepaymentReceipt = [
            1209 => 4, // FFD 1.2
            1054 => 1, // Приход
            1214 => 1, // Предоплата 100%
            1212 => 10, // Платёж
            1020 => (string) $grossMinor,
            1081 => (string) $grossMinor,
            'items' => $ffdItems,
            'builder_class' => $this->receiptBuilder::class,
        ];

        $closingReceipt = [
            1209 => 4, // FFD 1.2
            1054 => 1, // Приход
            1214 => 4, // Полный расчёт
            1020 => (string) $grossMinor,
            1081 => '0',
            1215 => (string) $grossMinor, // Зачёт предоплаты (аванса)
            'items' => $ffdItems,
        ];

        return [
            'kkt_prepayment_receipt' => $prepaymentReceipt,
            'kkt_closing_receipt' => $closingReceipt,
            'edo_document' => $edoDocument,
        ];
    }

    /**
     * Emits `Возврат прихода` (`tag 1054 = 2`) and ЭДО УКД 5.02 (`29@`) ONLY after verifying:
     * 1. Active `trf_grant_freezes` row (`state = 'frozen'`).
     * 2. Unconsumed `ControLLM` AI credit balance >= `$refundAiCreditsMinor`.
     *
     * @return array{
     *     document_id: string,
     *     kkt_refund_receipt: array<string|int, mixed>,
     *     edo_ukd_502: array<string, mixed>
     * }
     */
    #[\NoDiscard]
    public function issueRefundReceiptWithPreconditions(
        string $accountId,
        string $invoiceId,
        string $grantId,
        string $refundCommandId,
        int $refundNetMinor,
        int $refundVatMinor,
        int $refundGrossMinor,
        int $refundAiCreditsMinor = 0,
        ?DateTimeImmutable $issuedAt = null,
    ): array {
        if (trim($refundCommandId) === '' || trim($accountId) === '' || trim($invoiceId) === '' || trim($grantId) === ''
            || $refundGrossMinor <= 0 || $refundNetMinor < 0 || $refundVatMinor < 0 || $refundAiCreditsMinor < 0
            || $refundGrossMinor - $refundVatMinor !== $refundNetMinor) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'billing.invalid_refund',
                detail: 'The refund identifiers and the net, VAT and gross amount breakdown must be valid.',
            );
        }

        $freezeOk = $this->isGrantFrozen($accountId, $grantId, $refundCommandId);
        if (!$freezeOk) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'billing.refund_preconditions_unmet',
                detail: 'KKT refund receipt requires an active frozen grant in entitlements.trf_grant_freezes.',
                context: [
                    'account_id' => $accountId,
                    'grant_id' => $grantId,
                    'missing' => 'trf_grant_freezes',
                ],
                httpStatusOverride: 409,
            );
        }

        if ($refundAiCreditsMinor > 0 && !$this->hasSufficientAiCredits($accountId, $refundAiCreditsMinor)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'billing.refund_preconditions_unmet',
                detail: 'KKT refund receipt requires unconsumed AI credit balance in ControLLM covering the refund.',
                context: [
                    'account_id' => $accountId,
                    'required_credits_minor' => $refundAiCreditsMinor,
                    'missing' => 'controllm_balance',
                ],
                httpStatusOverride: 409,
            );
        }

        $now = ($issuedAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));

        $refundReceipt = [
            1209 => 4, // FFD 1.2
            1054 => 2, // Возврат прихода
            1214 => 4, // Полный расчёт
            1020 => (string) $refundGrossMinor,
            1081 => (string) $refundGrossMinor,
            'invoice_id' => $invoiceId,
            'refund_command_id' => $refundCommandId,
            'grant_id' => $grantId,
            'refund_ai_credits_minor' => $refundAiCreditsMinor,
        ];

        $ukd502 = $this->buildUkd502Envelope(
            invoiceId: $invoiceId,
            accountId: $accountId,
            deltaNetMinor: -$refundNetMinor,
            deltaVatMinor: -$refundVatMinor,
            deltaGrossMinor: -$refundGrossMinor,
            issuedAt: $now,
        );

        $db = $this->db() ?? throw new DomainProblem(
            category: ProblemCategory::Unavailable,
            errorCode: 'billing.refund_store_unavailable',
            detail: 'The fiscal document store is unavailable.',
        );

        return $db->transaction(static function () use ($db, $accountId, $invoiceId, $grantId, $refundCommandId, $refundReceipt, $ukd502, $now): array {
            // Recheck the freeze under a nonblocking row lock. Its primary key also fences duplicate inserts.
            $docId = $db->scalar(
                <<<'SQL'
                SELECT id FROM entitlements.trf_grant_freezes
                 WHERE account_id = CAST(? AS uuid) AND grant_id = CAST(? AS uuid)
                   AND refund_command_id = CAST(? AS uuid) AND state = 'frozen'
                 FOR UPDATE SKIP LOCKED
                SQL,
                [$accountId, $grantId, $refundCommandId],
                false,
            );
            if (!is_string($docId)) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'billing.refund_preconditions_unmet',
                    detail: 'The refund freeze is unavailable or in use.',
                );
            }

            // Match historical documents too. On replay only the original issue time is authoritative.
            $receiptJson = json_encode($refundReceipt, JSON_THROW_ON_ERROR);
            $documentJson = json_encode($ukd502, JSON_THROW_ON_ERROR);
            $existing = $db->selectOne(
                <<<'SQL'
                SELECT id, kkt_receipt_json, edo_payload_json,
                       kkt_receipt_json = CAST(? AS jsonb)
                       AND (edo_payload_json - 'issued_at') = (CAST(? AS jsonb) - 'issued_at') AS matches
                  FROM billing.cp_fiscal_edo_documents
                 WHERE account_id = CAST(? AS uuid) AND document_kind = 'ukd_502_refund'
                   AND kkt_receipt_json->>'refund_command_id' = ?
                 LIMIT 1
                SQL,
                [$receiptJson, $documentJson, $accountId, $refundCommandId],
                false,
            );
            if ($existing !== null) {
                if ($existing->matches !== true) {
                    throw new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'billing.refund_command_conflict',
                        detail: 'The refund command is already associated with a different document.',
                    );
                }

                return [
                    'document_id' => $existing->id,
                    'kkt_refund_receipt' => json_decode($existing->kkt_receipt_json, true, flags: JSON_THROW_ON_ERROR),
                    'edo_ukd_502' => json_decode($existing->edo_payload_json, true, flags: JSON_THROW_ON_ERROR),
                ];
            }

            $db->statement(
                <<<'SQL'
                INSERT INTO billing.cp_fiscal_edo_documents (
                    id,
                    account_id,
                    invoice_id,
                    document_kind,
                    format_version,
                    edo_status,
                    kkt_receipt_json,
                    edo_payload_json,
                    issued_at
                ) VALUES (
                    CAST(? AS uuid),
                    CAST(? AS uuid),
                    CAST(? AS uuid),
                    'ukd_502_refund',
                    ?,
                    NULL,
                    CAST(? AS jsonb),
                    CAST(? AS jsonb),
                    CAST(? AS timestamptz)
                )
                SQL,
                [
                    $docId,
                    $accountId,
                    $invoiceId,
                    self::UKD_502_FORMAT,
                    $receiptJson,
                    $documentJson,
                    $now->format('Y-m-d\TH:i:s.u\Z'),
                ],
            );

            return [
                'document_id' => $docId,
                'kkt_refund_receipt' => $refundReceipt,
                'edo_ukd_502' => $ukd502,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function buildUpd503Envelope(
        string $invoiceId,
        string $accountId,
        int $updStatus,
        int $netMinor,
        int $vatMinor,
        int $grossMinor,
        DateTimeImmutable $issuedAt,
    ): array {
        return [
            'document_kind' => 'upd_503',
            'format_version' => self::UPD_503_FORMAT,
            'order_code' => self::UPD_503_ORDER_CODE,
            'knd' => self::UPD_503_KND,
            'status' => $updStatus,
            'invoice_id' => $invoiceId,
            'account_id' => $accountId,
            'total_net_minor' => $netMinor,
            'total_vat_minor' => $vatMinor,
            'total_gross_minor' => $grossMinor,
            'issued_at' => $issuedAt->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildUkd502Envelope(
        string $invoiceId,
        string $accountId,
        int $deltaNetMinor,
        int $deltaVatMinor,
        int $deltaGrossMinor,
        DateTimeImmutable $issuedAt,
    ): array {
        return [
            'document_kind' => 'ukd_502',
            'format_version' => self::UKD_502_FORMAT,
            'order_code' => self::UKD_502_ORDER_CODE,
            'knd' => self::UKD_502_KND,
            'invoice_id' => $invoiceId,
            'account_id' => $accountId,
            'delta_net_minor' => $deltaNetMinor,
            'delta_vat_minor' => $deltaVatMinor,
            'delta_gross_minor' => $deltaGrossMinor,
            'issued_at' => $issuedAt->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    private function isGrantFrozen(string $accountId, string $grantId, string $refundCommandId): bool
    {
        if ($this->grantFreezeCheck !== null) {
            return ($this->grantFreezeCheck)($accountId, $grantId, $refundCommandId);
        }

        $db = $this->db();
        if ($db === null) {
            return false;
        }

        $row = $db->selectOne(
            <<<'SQL'
            SELECT 1 AS ok
              FROM entitlements.trf_grant_freezes
             WHERE account_id = CAST(? AS uuid)
               AND grant_id = CAST(? AS uuid)
               AND refund_command_id = CAST(? AS uuid)
               AND state = 'frozen'
             LIMIT 1
            SQL,
            [$accountId, $grantId, $refundCommandId],
            false,
        );

        return $row !== null;
    }

    private function hasSufficientAiCredits(string $accountId, int $requiredCreditsMinor): bool
    {
        if ($this->controLlmBalanceCheck !== null) {
            return ($this->controLlmBalanceCheck)($accountId, $requiredCreditsMinor);
        }

        $db = $this->db();
        if ($db === null) {
            return false;
        }

        $row = $db->selectOne(
            <<<'SQL'
            SELECT (granted_minor - reserved_minor - captured_minor) AS available_minor
              FROM ai_metering.ai_credit_accounts
             WHERE account_id = CAST(? AS uuid)
            SQL,
            [$accountId],
            false,
        );

        if ($row === null) {
            return false;
        }

        $data = is_array($row) ? $row : (array) $row;

        return ((int) ($data['available_minor'] ?? 0)) >= $requiredCreditsMinor;
    }

    private function db(): ?ConnectionInterface
    {
        if ($this->connection === null) {
            return null;
        }

        return $this->connection instanceof Closure ? ($this->connection)() : $this->connection;
    }
}
