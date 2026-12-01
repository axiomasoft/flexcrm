<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Domain;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use InvalidArgumentException;

final class UsageFactV2Mapper
{
    public const string SPEC = '2027-01';
    public const string SCHEMA = 'usage.fact.v2';

    private const array UNITS = [
        'ai.credits' => 'credit',
        'storage.active_bytes' => 'byte',
        'org.seats' => 'seat',
    ];

    /**
     * @param array<string, mixed> $line Verified Tariffler billable-line payload.
     * @return array<string, mixed>
     */
    public function map(array $line, string $sellerRef, string $sourceRef, string $outboxId, string $digest, ?string $previousDigest): array
    {
        ZeroFloatAssertion::assertNoFloatsRecursive($line);
        $meter = self::text($line['meter'] ?? null);
        $unit = self::UNITS[$meter] ?? null;
        $mapping = $line['commercial_mapping'] ?? null;
        if ($unit === null || ($line['unit'] ?? null) !== $unit || !is_array($mapping)) {
            throw new InvalidArgumentException('Unknown billable meter, source unit or commercial mapping.');
        }
        $revision = BigInteger::of(self::text($line['export_revision'] ?? null))->toInt();
        if ($revision < 1 || $revision > 9_007_199_254_740_991 || ($revision === 1) !== ($previousDigest === null)
            || ($previousDigest !== null && preg_match('/\Asha256:[a-f0-9]{64}\z/', $previousDigest) !== 1)) {
            throw new InvalidArgumentException('Billium requires the previous committed fact digest for a correction.');
        }
        $quantity = $this->creditQuantity(
            self::text($line['quantity'] ?? null),
            self::text($mapping['creditsPerUnit'] ?? ($unit === 'credit' ? '1' : null)),
        );
        $start = self::instant($line['from'] ?? null);
        $end = self::instant($line['until'] ?? null);
        if ($start >= $end) {
            throw new InvalidArgumentException('Usage fact interval is empty.');
        }
        $factId = self::text($line['fact_id'] ?? null);
        $body = [
            'schema' => self::SCHEMA,
            'sellerRef' => self::text($sellerRef),
            'source' => self::text($sourceRef),
            'factId' => $factId,
            'revision' => $revision,
            'metricRef' => $meter,
            'metricVersion' => self::text($mapping['metricVersion'] ?? null),
            'metricDigest' => self::text($mapping['metricDigest'] ?? null),
            'unit' => 'credit',
            'attribution' => [
                'customerRef' => self::ref($mapping['customerRef'] ?? null),
                'billingAccountRef' => self::ref($mapping['billingAccountRef'] ?? null),
                'subjectRef' => self::ref($mapping['subjectRef'] ?? null),
                'componentRef' => self::ref($mapping['componentRef'] ?? null),
                'agreementRef' => self::ref($mapping['agreementRef'] ?? null),
                'agreementRevision' => $mapping['agreementRevision'] ?? null,
                'attributionVersion' => 'host_snapshot/1',
                'effectiveAt' => self::instant($mapping['effectiveAt'] ?? $mapping['periodStart'] ?? null),
            ],
            'interval' => ['start' => $start, 'end' => $end],
            'eventAt' => $start,
            'receivedAt' => $end,
            'value' => ['kind' => 'decimal', 'quantity' => $quantity],
            'grouping' => $mapping['grouping'] ?? [],
            'billableStream' => [
                'mode' => 'normalized_net_billable',
                'policy' => 'exclusive_commercial_basis/1',
                'commercialBasisRef' => self::ref($line['commercial_basis'] ?? null),
                'normalizationRef' => self::text($mapping['normalizationRef'] ?? null),
            ],
            'provenance' => [
                'collector' => 'tariffler-billable-feed',
                'version' => '1',
                'sourceRef' => self::text($line['space'] ?? null).':'.$outboxId,
                'sourceDigest' => 'sha256:'.$digest,
            ],
        ];
        if ($previousDigest !== null) {
            $body['correction'] = [
                'correctionRef' => 'tariffler:'.$outboxId,
                'supersedesRevision' => $revision - 1,
                'originalFactDigest' => $previousDigest,
            ];
        }

        return $body;
    }

    public function creditQuantity(string $quantity, string $creditsPerUnit): string
    {
        foreach ([$quantity, $creditsPerUnit] as $decimal) {
            if (preg_match('/\A(?:0|[1-9][0-9]{0,37})(?:\.[0-9]{1,9})?\z/', $decimal) !== 1) {
                throw new InvalidArgumentException('Credit quantities and scale factors require unsigned decimals.');
            }
        }
        $factor = BigDecimal::of($creditsPerUnit);
        $credit = BigDecimal::of($quantity)->multipliedBy($factor)->strippedOfTrailingZeros();
        if ($factor->isZero() || $credit->getScale() > 9 || $credit->isGreaterThan('999999999999999999999999.999999999')) {
            throw new InvalidArgumentException('Credit quantity exceeds exact NUMERIC(33,9) precision or has a zero conversion factor.');
        }

        return (string) $credit;
    }

    public static function instant(mixed $timestamp): string
    {
        $text = self::text($timestamp);
        if (preg_match('/\A\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}(?::?\d{2})?)\z/', $text) !== 1) {
            throw new InvalidArgumentException('Expected an absolute usage fact timestamp.');
        }
        $instant = new DateTimeImmutable($text);
        if (DateTimeImmutable::getLastErrors() !== false) {
            throw new InvalidArgumentException('Invalid usage fact timestamp.');
        }

        return $instant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    private static function ref(mixed $value): string
    {
        return self::text(is_array($value) ? ($value['external_id'] ?? null) : $value);
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value) || $value === '' || str_contains($value, "\0")) {
            throw new InvalidArgumentException('Missing pinned usage fact field.');
        }

        return $value;
    }
}
