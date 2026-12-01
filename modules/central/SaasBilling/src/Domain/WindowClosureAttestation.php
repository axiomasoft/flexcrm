<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Domain;

use Brick\Math\BigInteger;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class WindowClosureAttestation
{
    public const string EVENT = 'metering.usage.window_closed';

    public DateTimeImmutable $rangeStart;
    public DateTimeImmutable $rangeEnd;
    public DateTimeImmutable $completeAt;
    public string $proofField;

    /** @param array<string, mixed> $claims */
    public function __construct(public array $claims)
    {
        if (($claims['event_type'] ?? null) !== self::EVENT
            || !in_array($claims['environment'] ?? null, ['test', 'live'], true)
            || !is_int($claims['generation'] ?? null) || $claims['generation'] < 1) {
            throw new InvalidArgumentException('Invalid window closure identity.');
        }
        foreach (['space_id', 'window_id'] as $field) {
            if (preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', self::text($claims, $field)) !== 1) {
                throw new InvalidArgumentException('Invalid Tariffler window UUID.');
            }
        }
        foreach (['installation_ref', 'seller_ref', 'source_ref', 'key_id'] as $field) {
            if (strlen(self::text($claims, $field)) > 200) {
                throw new InvalidArgumentException('Invalid billable feed reference.');
            }
        }
        $count = self::unsigned($claims, 'fact_count');
        $watermark = self::unsigned($claims, 'producer_seq_watermark');
        if ($count->isGreaterThan($watermark) || $count->isZero() !== $watermark->isZero()) {
            throw new InvalidArgumentException('Fact count and producer sequence disagree.');
        }
        $this->proofField = $count->isZero() ? 'empty_window_proof_digest' : 'facts_merkle_digest';
        self::digest($claims, $this->proofField);
        self::digest($claims, 'manifest_digest');
        if ($claims['generation'] > 1) {
            self::digest($claims, 'prior_manifest_digest');
        } elseif (!array_key_exists('prior_manifest_digest', $claims) || $claims['prior_manifest_digest'] !== null) {
            throw new InvalidArgumentException('An initial window closure cannot have a predecessor.');
        }
        if (count($claims) !== 17 || array_key_exists($count->isZero() ? 'facts_merkle_digest' : 'empty_window_proof_digest', $claims)) {
            throw new InvalidArgumentException('Expected one window proof of the corresponding kind.');
        }

        $this->rangeStart = self::instant($claims, 'range_start');
        $this->rangeEnd = self::instant($claims, 'range_end');
        $this->completeAt = self::instant($claims, 'complete_at');
        if ($this->rangeStart >= $this->rangeEnd || $this->completeAt != $this->rangeEnd->modify('+900 seconds')) {
            throw new InvalidArgumentException('Invalid signed completeness range.');
        }
    }

    public function assertDestination(
        string $spaceId,
        string $windowId,
        string $installationRef,
        string $sellerRef,
        string $environment,
        string $sourceRef,
    ): void {
        $expected = [
            'space_id' => $spaceId,
            'window_id' => $windowId,
            'installation_ref' => $installationRef,
            'seller_ref' => $sellerRef,
            'environment' => $environment,
            'source_ref' => $sourceRef,
        ];
        foreach ($expected as $field => $value) {
            if ($this->claims[$field] !== $value) {
                throw new InvalidArgumentException('The signed closure differs from the destination.');
            }
        }
    }

    /** @param array<string, mixed> $claims */
    private static function text(array $claims, string $key): string
    {
        $value = $claims[$key] ?? null;
        if (!is_string($value) || $value === '' || str_contains($value, "\0")) {
            throw new InvalidArgumentException('Missing window closure field '.$key);
        }

        return $value;
    }

    /** @param array<string, mixed> $claims */
    private static function unsigned(array $claims, string $key): BigInteger
    {
        $value = self::text($claims, $key);
        if (preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid window closure counter '.$key);
        }

        return BigInteger::of($value);
    }

    /** @param array<string, mixed> $claims */
    private static function digest(array $claims, string $key): void
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', self::text($claims, $key)) !== 1) {
            throw new InvalidArgumentException('Invalid window closure digest '.$key);
        }
    }

    /** @param array<string, mixed> $claims */
    private static function instant(array $claims, string $key): DateTimeImmutable
    {
        $text = self::text($claims, $key);
        $format = 'Y-m-d\TH:i:s.u\Z';
        $instant = DateTimeImmutable::createFromFormat('!'.$format, $text, new DateTimeZone('UTC'));
        if ($instant === false || $instant->format($format) !== $text) {
            throw new InvalidArgumentException('Invalid window closure time '.$key);
        }

        return $instant;
    }
}
