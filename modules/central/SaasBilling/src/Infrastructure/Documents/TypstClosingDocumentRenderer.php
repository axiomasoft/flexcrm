<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Documents;

use Billium\Contracts\Data\Currency;
use Billium\Contracts\Data\Money;
use Billium\Documents\Contracts\DocumentRenderer;
use Billium\Documents\Data\RenderDocumentInput;
use Billium\Documents\Data\RenderedArtifact;
use Brick\Math\BigDecimal;
use FlexCrm\Modules\SaasBilling\Domain\Tax\RuVatCalculator;
use InvalidArgumentException;
use RuntimeException;

final readonly class TypstClosingDocumentRenderer implements DocumentRenderer
{
    public function __construct(private VaulterBillingDocumentStoreAdapter $files) {}

    public function rendererName(): string
    {
        return 'flexcrm-files-typst';
    }

    public function rendererVersion(): string
    {
        return '1';
    }

    public function render(RenderDocumentInput $input): RenderedArtifact
    {
        $template = match ($input->documentType->value) {
            'upd', 'universal_transfer' => 'upd_503_v1',
            'act' => 'act_v1',
            'proforma' => 'proforma_v1',
            'invoice' => 'invoice_v1',
            default => throw new InvalidArgumentException('The legal document type has no P8.3 template.'),
        };
        if ($input->templateId !== $template || $input->templateVersion !== '1' || $input->currency !== 'RUB'
            || $input->assetRefs !== []) {
            throw new InvalidArgumentException('The requested template does not match the frozen RUB billing document.');
        }
        $snapshot = $this->snapshot($input, $template);
        $uploadKey = 'typst:'.hash('sha256', json_encode([$input->legalDocumentRef, $input->documentRevision,
            $input->approvedSnapshotDigest, $input->templateDigest, $input->locale], JSON_THROW_ON_ERROR));
        $response = $this->files->call('render', $input->sellerRef, $input->environment, $uploadKey, [
            'template_code' => $template, 'template_version' => $input->templateVersion, 'template_digest' => $input->templateDigest,
            'approved_snapshot_digest' => $input->approvedSnapshotDigest, 'snapshot' => $snapshot, 'format' => 'pdf_a2b',
        ]);
        $base64 = $response->bytes_base64 ?? null;
        $bytes = is_string($base64) ? base64_decode($base64, true) : false;
        if ($bytes === false || !str_starts_with($bytes, '%PDF-') || ($response->content_type ?? null) !== 'application/pdf'
            || ($response->template_digest ?? null) !== $input->templateDigest
            || ($response->approved_snapshot_digest ?? null) !== $input->approvedSnapshotDigest
            || ($response->output_digest ?? null) !== 'sha256:'.hash('sha256', $bytes)) {
            throw new RuntimeException('Files returned a different template, approved snapshot or PDF digest.');
        }

        return new RenderedArtifact('application/pdf', $bytes, $response->output_digest);
    }

    /** @return array<string, mixed> */
    public function snapshot(RenderDocumentInput $input, string $template): array
    {
        $issued = $input->displayMetadata['issuedOn'] ?? $input->taxSnapshot['taxPoint'] ?? null;
        $date = RuVatCalculator::localDate(RuVatCalculator::parseTaxPoint(self::required($issued)));
        $seller = self::party($input->sellerSnapshot);
        $buyer = self::party($input->buyerSnapshot);
        if (preg_match('/\A[0-9]{10}(?:[0-9]{2})?\z/', $seller['inn']) !== 1) {
            throw new InvalidArgumentException('The frozen billing seller INN is invalid.');
        }
        $isIp = strlen($seller['inn']) === 12;
        if ($template === 'upd_503_v1' && $isIp) {
            if (preg_match('/\A[0-9]{15}\z/', $seller['ogrn_or_ogrnip']) !== 1) {
                throw new InvalidArgumentException('The frozen billing seller OGRNIP is invalid.');
            }
            $seller['ogrnip_issued_date'] = RuVatCalculator::localDate(
                RuVatCalculator::parseTaxPoint(self::required($input->sellerSnapshot['ogrnip_issued_date'] ?? null)),
            );
        }
        $advanceInvoices = $input->termsSnapshot['advanceInvoiceRefs'] ?? [];
        if (!is_array($advanceInvoices) || !array_is_list($advanceInvoices)) {
            throw new InvalidArgumentException('The frozen advance invoice references must form a list.');
        }
        if ($template === 'upd_503_v1' && $date >= '2026-04-01'
            && ($input->termsSnapshot['advanceOffsetMinor'] ?? 0) > 0 && $advanceInvoices === []) {
            throw new InvalidArgumentException('UPD row 5b requires the frozen advance invoice references.');
        }

        $rows = [];
        $status = 2;
        foreach ($input->linesSnapshot as $index => $line) {
            $rate = self::required($line['taxRate'] ?? null);
            if (preg_match('/\A(?:0(?:\.\d{1,8})?)\z/', $rate) !== 1) {
                throw new InvalidArgumentException('Frozen line VAT rate is invalid.');
            }
            $ratePercent = BigDecimal::of($rate)->multipliedBy(100)->strippedOfTrailingZeros();
            $taxLabel = $ratePercent->isZero() ? 'Без НДС' : $ratePercent.'%';
            if (!$ratePercent->isZero()) {
                $status = 1;
            }
            array_push($rows, (string) ($index + 1), self::required($line['description'] ?? null),
                self::required($line['quantity'] ?? null), self::required($line['unitPriceDecimal'] ?? null),
                self::amount($line['netMinor']), $taxLabel, self::amount($line['taxMinor']), self::amount($line['grossMinor']));
        }
        if ($rows === []) {
            throw new InvalidArgumentException('A billing document requires at least one frozen line.');
        }

        return [
            'number' => self::required($input->legalNumber), 'date' => $date, 'seller' => $seller, 'buyer' => $buyer,
            'status' => $status, 'include_row_5b' => $template === 'upd_503_v1' && $date >= '2026-04-01',
            'advance_invoice_refs' => implode('; ', array_map(self::required(...), $advanceInvoices)), 'rows' => $rows,
            'subtotal' => self::amount($input->subtotalMinor), 'tax' => self::amount($input->taxMinor),
            'total' => self::amount($input->totalMinor), 'currency' => 'RUB',
        ];
    }

    private static function party(array $party): array
    {
        return ['name' => self::required($party['name'] ?? null), 'inn' => (string) ($party['inn'] ?? ''),
            'kpp' => (string) ($party['kpp'] ?? ''), 'address' => (string) ($party['address'] ?? ''),
            'ogrn_or_ogrnip' => (string) ($party['ogrn_or_ogrnip'] ?? ''), 'ogrnip_issued_date' => ''];
    }

    private static function amount(int $minor): string
    {
        return (new Money($minor, Currency::of('RUB')))->amount();
    }

    private static function required(mixed $text): string
    {
        return is_string($text) && trim($text) !== '' ? $text : throw new InvalidArgumentException('Required frozen document text is absent.');
    }
}
