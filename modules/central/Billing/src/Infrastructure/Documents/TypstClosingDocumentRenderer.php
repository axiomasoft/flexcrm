<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Documents;

use Billium\Laravel\Host\Driver;
use Billium\Laravel\Wire\JsonObject;
use Brick\Math\BigDecimal;
use FlexCrm\Modules\Billing\Domain\Tax\RuVatCalculator;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

/**
 * Host SPI driver (`document.render`) rendering RU closing documents via Files Typst service.
 */
final readonly class TypstClosingDocumentRenderer implements Driver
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

    public function invoke(string $operation, JsonObject $input, ?string $idempotencyKey): stdClass|string|null
    {
        if ($operation !== 'document.render') {
            throw new InvalidArgumentException("Unsupported document renderer SPI operation: {$operation}");
        }
        $payload = json_decode(json_encode($input->fields(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new InvalidArgumentException('Invalid document render SPI payload.');
        }

        $artifact = $this->render($payload);

        return (object) $artifact;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{contentType: string, bytesBase64: string, outputDigest: string}
     */
    public function render(array $input): array
    {
        $documentType = (string) ($input['documentType'] ?? '');
        $template = match ($documentType) {
            'upd', 'universal_transfer' => 'upd_503_v1',
            'act' => 'act_v1',
            'proforma' => 'proforma_v1',
            'invoice' => 'invoice_v1',
            default => throw new InvalidArgumentException('The legal document type has no P8.3 template.'),
        };
        if (($input['templateId'] ?? null) !== $template
            || ($input['templateVersion'] ?? null) !== '1'
            || ($input['currency'] ?? null) !== 'RUB'
            || (($input['assetRefs'] ?? []) !== [])) {
            throw new InvalidArgumentException('The requested template does not match the frozen RUB billing document.');
        }
        $snapshot = $this->snapshot($input, $template);
        $uploadKey = 'typst:'.hash('sha256', json_encode([
            $input['legalDocumentRef'] ?? '', $input['documentRevision'] ?? '',
            $input['approvedSnapshotDigest'] ?? '', $input['templateDigest'] ?? '', $input['locale'] ?? '',
        ], JSON_THROW_ON_ERROR));
        $response = $this->files->call('render', (string) $input['sellerRef'], (string) $input['environment'], $uploadKey, [
            'template_code' => $template,
            'template_version' => (string) $input['templateVersion'],
            'template_digest' => (string) $input['templateDigest'],
            'approved_snapshot_digest' => (string) $input['approvedSnapshotDigest'],
            'snapshot' => $snapshot,
            'format' => 'pdf_a2b',
        ]);
        $base64 = $response->bytes_base64 ?? null;
        $bytes = is_string($base64) ? base64_decode($base64, true) : false;
        if ($bytes === false || !str_starts_with($bytes, '%PDF-')
            || ($response->content_type ?? null) !== 'application/pdf'
            || ($response->template_digest ?? null) !== $input['templateDigest']
            || ($response->approved_snapshot_digest ?? null) !== $input['approvedSnapshotDigest']
            || ($response->output_digest ?? null) !== 'sha256:'.hash('sha256', $bytes)) {
            throw new RuntimeException('Files returned a different template, approved snapshot or PDF digest.');
        }

        return [
            'contentType' => 'application/pdf',
            'bytesBase64' => base64_encode($bytes),
            'outputDigest' => (string) $response->output_digest,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function snapshot(array $input, string $template): array
    {
        $displayMeta = is_array($input['displayMetadata'] ?? null) ? $input['displayMetadata'] : [];
        $taxSnapshot = is_array($input['taxSnapshot'] ?? null) ? $input['taxSnapshot'] : [];
        $termsSnapshot = is_array($input['termsSnapshot'] ?? null) ? $input['termsSnapshot'] : [];
        $sellerSnapshot = is_array($input['sellerSnapshot'] ?? null) ? $input['sellerSnapshot'] : [];
        $buyerSnapshot = is_array($input['buyerSnapshot'] ?? null) ? $input['buyerSnapshot'] : [];
        $linesSnapshot = is_array($input['linesSnapshot'] ?? null) ? $input['linesSnapshot'] : [];

        $issued = $displayMeta['issuedOn'] ?? $taxSnapshot['taxPoint'] ?? null;
        $date = RuVatCalculator::localDate(RuVatCalculator::parseTaxPoint(self::required($issued)));
        $seller = self::party($sellerSnapshot);
        $buyer = self::party($buyerSnapshot);
        if (preg_match('/\A[0-9]{10}(?:[0-9]{2})?\z/', $seller['inn']) !== 1) {
            throw new InvalidArgumentException('The frozen billing seller INN is invalid.');
        }
        $isIp = strlen($seller['inn']) === 12;
        if ($template === 'upd_503_v1' && $isIp) {
            if (preg_match('/\A[0-9]{15}\z/', $seller['ogrn_or_ogrnip']) !== 1) {
                throw new InvalidArgumentException('The frozen billing seller OGRNIP is invalid.');
            }
            $seller['ogrnip_issued_date'] = RuVatCalculator::localDate(
                RuVatCalculator::parseTaxPoint(self::required($sellerSnapshot['ogrnip_issued_date'] ?? null)),
            );
        }
        $advanceInvoices = $termsSnapshot['advanceInvoiceRefs'] ?? [];
        if (!is_array($advanceInvoices) || !array_is_list($advanceInvoices)) {
            throw new InvalidArgumentException('The frozen advance invoice references must form a list.');
        }
        if ($template === 'upd_503_v1' && $date >= '2026-04-01'
            && ($termsSnapshot['advanceOffsetMinor'] ?? 0) > 0 && $advanceInvoices === []) {
            throw new InvalidArgumentException('UPD row 5b requires the frozen advance invoice references.');
        }

        $rows = [];
        $status = 2;
        foreach ($linesSnapshot as $index => $line) {
            if (!is_array($line)) {
                throw new InvalidArgumentException('Frozen document line must be an array.');
            }
            $rate = self::required($line['taxRate'] ?? null);
            if (preg_match('/\A(?:0(?:\.\d{1,8})?)\z/', $rate) !== 1) {
                throw new InvalidArgumentException('Frozen line VAT rate is invalid.');
            }
            $ratePercent = BigDecimal::of($rate)->multipliedBy(100)->strippedOfTrailingZeros();
            $taxLabel = $ratePercent->isZero() ? 'Без НДС' : $ratePercent.'%';
            if (!$ratePercent->isZero()) {
                $status = 1;
            }
            array_push(
                $rows,
                (string) ($index + 1),
                self::required($line['description'] ?? null),
                self::required($line['quantity'] ?? null),
                self::required($line['unitPriceDecimal'] ?? null),
                self::amount((int) $line['netMinor']),
                $taxLabel,
                self::amount((int) $line['taxMinor']),
                self::amount((int) $line['grossMinor']),
            );
        }
        if ($rows === []) {
            throw new InvalidArgumentException('A billing document requires at least one frozen line.');
        }

        return [
            'number' => self::required($input['legalNumber'] ?? null),
            'date' => $date,
            'seller' => $seller,
            'buyer' => $buyer,
            'status' => $status,
            'include_row_5b' => $template === 'upd_503_v1' && $date >= '2026-04-01',
            'advance_invoice_refs' => implode('; ', array_map(self::required(...), $advanceInvoices)),
            'rows' => $rows,
            'subtotal' => self::amount((int) ($input['subtotalMinor'] ?? 0)),
            'tax' => self::amount((int) ($input['taxMinor'] ?? 0)),
            'total' => self::amount((int) ($input['totalMinor'] ?? 0)),
            'currency' => 'RUB',
        ];
    }

    /**
     * @param array<string, mixed> $party
     * @return array<string, string>
     */
    private static function party(array $party): array
    {
        return [
            'name' => self::required($party['name'] ?? null),
            'inn' => (string) ($party['inn'] ?? ''),
            'kpp' => (string) ($party['kpp'] ?? ''),
            'address' => (string) ($party['address'] ?? ''),
            'ogrn_or_ogrnip' => (string) ($party['ogrn_or_ogrnip'] ?? ''),
            'ogrnip_issued_date' => '',
        ];
    }

    private static function amount(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);

        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
    }

    private static function required(mixed $text): string
    {
        return is_string($text) && trim($text) !== '' ? $text : throw new InvalidArgumentException('Required frozen document text is absent.');
    }
}
