<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Fiscal;

use Billium\Execution\Enums\Fiscal\FiscalReceiptKind;
use Brick\Math\BigInteger;
use DateTimeImmutable;
use FlexCrm\Modules\SaasBilling\Domain\Tax\Ffd12VatTagMapper;
use FlexCrm\Modules\SaasBilling\Domain\Tax\RuVatCalculator;
use FlexCrm\Modules\SaasBilling\Domain\Tax\RuVatRate;
use InvalidArgumentException;

final readonly class Ffd12ReceiptPayloadBuilder
{
    public function __construct(private Ffd12VatTagMapper $tags, private RuVatCalculator $vat) {}

    /**
     * @param array<string, mixed> $snapshot Frozen Billium receipt payload, including its original line evidence.
     * @return array<string|int, mixed>|null Null means the settlement is exempt from KKT.
     */
    public function build(array $snapshot, FiscalReceiptKind $kind, int $totalMinor, DateTimeImmutable $receiptAt, bool $fiscalizeB2bSbp): ?array
    {
        $party = $snapshot['buyerKind'] ?? null;
        $method = $snapshot['paymentMethod'] ?? null;
        $stage = $snapshot['stage'] ?? null;
        $monthly = $snapshot['monthlyAggregate'] ?? false;
        $refund = in_array($kind, [FiscalReceiptKind::Refund, FiscalReceiptKind::CorrectionRefund], true);
        if (!in_array($party, ['b2b', 'b2c'], true) || !in_array($method, ['bank_wire', 'card', 'sbp'], true)
            || !in_array($stage, ['payment', 'closing', 'refund'], true) || !is_bool($monthly)
            || $refund !== ($stage === 'refund') || $totalMinor <= 0
            || ($monthly && ($party !== 'b2c' || $stage !== 'closing'))) {
            throw new InvalidArgumentException('Invalid or ineligible frozen FFD 1.2 receipt basis.');
        }
        if ($party === 'b2b' && ($method === 'bank_wire' || ($method === 'sbp' && !$fiscalizeB2bSbp))) {
            return null;
        }

        $advance = $stage === 'closing' ? ($snapshot['advanceOffsetMinor'] ?? null) : 0;
        $paymentMode = match ($stage) {
            'payment' => match ($snapshot['paymentKind'] ?? null) {
                'prepayment' => 1,
                'advance' => 3,
                default => throw new InvalidArgumentException('Frozen advance or prepayment kind is required.'),
            },
            'closing' => 4,
            'refund' => 4,
        };
        if (!is_int($advance) || $advance < 0 || $advance > $totalMinor || !is_array($snapshot['lines'] ?? null)
            || !array_is_list($snapshot['lines']) || $snapshot['lines'] === []) {
            throw new InvalidArgumentException('FFD advance offset or item basis is invalid.');
        }

        $items = [];
        $sum = BigInteger::zero();
        $originals = [];
        foreach ($snapshot['lines'] as $line) {
            $item = $this->item($line, $stage, $paymentMode);
            $originalRef = $item['originalFiscalLineRef'] ?? null;
            if ($originalRef !== null) {
                if (isset($originals[$originalRef])) {
                    throw new InvalidArgumentException('A refund receipt must allocate each original fiscal line once.');
                }
                $originals[$originalRef] = true;
            }
            $sum = $sum->plus($item[1043]);
            $items[] = $item;
        }
        if (!$sum->isEqualTo($totalMinor)) {
            throw new InvalidArgumentException('FFD receipt item totals do not match the durable fiscal intent.');
        }
        $cashless = $totalMinor - $advance;
        $payload = [1209 => 4, 1054 => $refund ? 2 : 1, 1020 => (string) $totalMinor, 1081 => (string) $cashless,
            1059 => $items, 'monthlyAggregate' => $monthly];
        if ($stage === 'closing') {
            $payload[1215] = (string) $advance;
        }
        if ($cashless > 0 && RuVatCalculator::localDate($receiptAt) >= '2027-03-01') {
            $payload[1234] = array_map(
                static fn (array $payment): array => [1235 => $payment],
                $this->cashlessPayments($snapshot['cashlessPayments'] ?? null, $cashless),
            );
        }

        return $payload;
    }

    private function item(array $line, string $stage, int $paymentMode): array
    {
        $amount = $line['grossMinor'] ?? null;
        $name = $line['name'] ?? null;
        if (!is_int($amount) || $amount <= 0 || !is_string($name) || trim($name) === '' || mb_strlen($name) > 128) {
            throw new InvalidArgumentException('FFD receipt line is missing its amount or name.');
        }

        $original = $stage === 'refund' ? ($line['originalFiscalLine'] ?? null) : $line;
        if (!is_array($original) || !is_string($original['taxPoint'] ?? null) || !is_int($original['vatBps'] ?? null)) {
            throw new InvalidArgumentException('FFD line requires a frozen tax point and VAT rate.');
        }
        $point = RuVatCalculator::parseTaxPoint($original['taxPoint']);
        $rate = RuVatRate::from($original['vatBps']);
        if (($rate === RuVatRate::Standard20 && RuVatCalculator::localDate($point) >= '2026-01-01')
            || ($rate === RuVatRate::Standard22 && RuVatCalculator::localDate($point) < '2026-01-01')) {
            throw new InvalidArgumentException('The standard VAT rate does not match the original tax point.');
        }

        $calculated = $stage === 'payment';
        $subject = $stage === 'payment' ? 10 : match ($line['subject'] ?? null) {
            'service' => 4,
            'intellectual_property' => 9,
            default => throw new InvalidArgumentException('FFD settlement subject is missing.'),
        };
        $item = [1030 => $name, 1023 => '1', 1079 => (string) $amount, 1043 => (string) $amount,
            1214 => $paymentMode, 1212 => $subject, 1199 => $this->tags->tag($rate, $calculated),
            1200 => (string) $this->vat->split($amount, $rate, true)['vat']];

        if ($stage === 'refund') {
            $ref = $original['ref'] ?? null;
            $originalGross = $original['grossMinor'] ?? null;
            $originalVat = $original['vatMinor'] ?? null;
            if (!is_string($ref) || $ref === '' || !is_int($originalGross) || $amount > $originalGross
                || !is_int($originalVat) || $originalVat < 0 || $originalVat > $originalGross
                || ($rate === RuVatRate::Exempt && $originalVat !== 0)) {
                throw new InvalidArgumentException('Refund must identify an original fiscal line and remain within its amount.');
            }
            $item[1200] = (string) $this->vat->fraction($amount, $originalVat, $originalGross);
            $item['originalFiscalLineRef'] = $ref;
            $item['originalTaxPoint'] = $original['taxPoint'];
        }

        return $item;
    }

    private function cashlessPayments(mixed $payments, int $cashless): array
    {
        if (!is_array($payments) || !array_is_list($payments) || $payments === []) {
            throw new InvalidArgumentException('FFD tag 1234 requires frozen cashless payment details from 2027-03-01.');
        }
        $tags = [];
        $sum = BigInteger::zero();
        foreach ($payments as $payment) {
            $amount = $payment['amountMinor'] ?? null;
            $method = $payment['methodCode'] ?? null;
            $id = $payment['id'] ?? null;
            if (!is_int($amount) || $amount <= 0 || !is_int($method) || $method < 0 || $method > 255
                || !is_string($id) || trim($id) === '' || strlen($id) > 256) {
                throw new InvalidArgumentException('Invalid FFD 1.2 cashless payment detail.');
            }
            $sum = $sum->plus($amount);
            $tags[] = [1082 => (string) $amount, 1236 => $method, 1237 => $id];
        }
        if (!$sum->isEqualTo($cashless)) {
            throw new InvalidArgumentException('Cashless payment details do not reconcile with the receipt.');
        }

        return $tags;
    }
}
