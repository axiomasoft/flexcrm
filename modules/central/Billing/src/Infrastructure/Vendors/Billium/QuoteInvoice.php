<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium;

use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Domain\Contracts\InvoiceRepository;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteBreakdown;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteLine;
use InvalidArgumentException;

/** @phpstan-import-type InvoiceRecord from InvoiceRepository */
final readonly class QuoteInvoice
{
    public string $binding;
    public string $id;
    public string $quoteId;
    public string $currency;
    public string $total;
    /** @var list<array{obligationRef:string,basisRef:string,componentRef:string,minor:string,taxMinor:string}> */
    public array $lines;

    /**
     * @param InvoiceRecord $invoice
     * @param array{sellerRef:string,installationRef:string,environment:string} $scope
     */
    public function __construct(
        array $invoice,
        public TariffQuoteBreakdown $quote,
        public array $scope,
        public string $tenant,
        public string $account,
        public string $customer,
        public string $authority,
        public string $intent,
    ) {
        $this->id = $invoice['id'];
        $this->quoteId = $invoice['quote_id'] ?? throw new InvalidArgumentException('Missing invoice quote.');
        $this->currency = $quote->currency;
        $this->total = (string) $quote->totalGross->toInt();
        foreach ([$this->id, $this->quoteId, $tenant, ...array_values($scope), $account, $customer, $authority, $intent] as $ref) {
            self::reference($ref);
        }
        $lines = array_map(static fn (TariffQuoteLine $line): array => $line->toCanonicalArray(), array_values($quote->lines));
        if ($invoice['account_id'] !== $quote->accountId || $invoice['seller_ref'] !== $scope['sellerRef']
            || $invoice['environment'] !== $scope['environment'] || $invoice['currency'] !== $quote->currency
            || $invoice['assignment_revision_id'] !== $quote->baseRevisionId
            || $invoice['total_gross_minor'] !== $quote->totalGross->toInt()
            || $invoice['total_net_minor'] !== $quote->totalNet->toInt()
            || $invoice['total_vat_minor'] !== $quote->totalVat->toInt()
            || self::digest($invoice['lines_json']) !== self::digest($lines)
            || $lines === [] || count($lines) > 500 || $invoice['total_gross_minor'] <= 0) {
            throw new InvalidArgumentException('Invoice does not match the locked quote and seller.');
        }

        $this->binding = self::digest([
            $scope, $tenant, $quote->accountId, $account, $customer, $authority, $intent,
            $this->id, $this->quoteId, $quote->quoteJcsHash, $invoice['buyer_kind'], $invoice['payment_method'],
        ]);
        $items = [];
        foreach (array_values($quote->lines) as $index => $line) {
            self::reference($line->slotKey);
            if ($scope['sellerRef'] !== $line->sellerRef || $line->gross->toInt() <= 0
                || $line->vat->toInt() < 0 || $line->vat->toInt() > $line->gross->toInt()
                || (str_starts_with($line->slotKey, 'pack:ai_credits_') && $line->slotKey !== 'pack:ai_credits_1m')) {
                throw new InvalidArgumentException('Invoice requires a separate seller, adjustment or pack contract.');
            }
            $items[] = [
                'obligationRef' => self::obligationRef($this->quoteId, $index),
                'basisRef' => self::digest([$this->binding, $index, $line->lineKey]),
                'componentRef' => $line->slotKey,
                'minor' => (string) $line->gross->toInt(),
                'taxMinor' => (string) $line->vat->toInt(),
            ];
        }
        $this->lines = $items;
    }

    public static function obligationRef(string $quoteId, int $index): string
    {
        return 'quote:'.$quoteId.':'.$index;
    }

    public static function reference(string $value): void
    {
        if (trim($value) === '' || strlen($value) > 200 || str_contains($value, chr(0))) {
            throw new InvalidArgumentException('Expected a non-empty Billium reference.');
        }
    }

    /** @param array<mixed> $fields */
    public static function digest(array $fields): string
    {
        return 'sha256:'.hash('sha256', (new JcsCanonicalizer())->canonicalize(json_encode($fields, JSON_THROW_ON_ERROR), true));
    }
}
