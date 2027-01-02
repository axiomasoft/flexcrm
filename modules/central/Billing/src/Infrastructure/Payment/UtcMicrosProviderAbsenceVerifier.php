<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Payment;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Modules\Billing\Domain\Problems\BillingProblems;
use Psr\Clock\ClockInterface;

/**
 * Verifies provider-signed `certified_absent` lookup proofs with strict UTC microseconds.
 */
final readonly class UtcMicrosProviderAbsenceVerifier
{
    private const string UTC_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    public function __construct(
        private FileSecretsMerchantCredentialsAdapter $credentials,
        private ClockInterface $clock,
    ) {}

    /**
     * @param array<string, mixed> $certificate
     * @param array<string, mixed> $binding
     */
    public function verify(BillingScope $scope, array $certificate, array $binding): void
    {
        $this->credentials->assertScope($scope);
        $now = $this->clock->now();
        $coverageThrough = self::parseUtcMicros((string) ($certificate['coverageThrough'] ?? ''));
        $expiresAt = self::parseUtcMicros((string) ($certificate['expiresAt'] ?? ''));
        $bindingDigest = self::bindingDigest($binding);
        if (($certificate['bindingDigest'] ?? null) !== $bindingDigest
            || $expiresAt <= $now
            || $coverageThrough >= $expiresAt
            || $coverageThrough > $now) {
            throw BillingProblems::admissionDenied('Provider absence proof lies outside the frozen binding or coverage window.');
        }
        $key = $this->credentials->proofKey(
            $scope,
            (string) $binding['merchantRevisionRef'],
            (string) $binding['merchantAccountRef'],
            'absence',
        );
        $sig = (string) ($certificate['signatureDigest'] ?? '');
        if ($sig === '' || !hash_equals(hash_hmac('sha256', self::canonicalProof($certificate, $bindingDigest), $key), $sig)) {
            throw BillingProblems::admissionDenied('Provider absence proof HMAC does not verify.');
        }
    }

    /**
     * @param array<string, mixed>|null $lookup
     * @param array<string, mixed> $binding
     * @return array<string, mixed>|null
     */
    public function fromLookup(BillingScope $scope, int $httpStatus, ?array $lookup, array $binding, string $providerReference): ?array
    {
        if ($httpStatus !== 200 || ($lookup['status'] ?? null) !== 'certified_absent'
            || ($lookup['providerReference'] ?? null) !== $providerReference) {
            return null;
        }
        $fields = [
            'certificateRef', 'providerNamespace', 'providerCompletenessWatermark', 'coverageFrom', 'coverageThrough',
            'closedDispatchManifestDigest', 'retirementProofDigest', 'egressFenceRef', 'qualificationEvidenceRef',
            'issuerRef', 'signatureDigest', 'expiresAt',
        ];
        foreach ($fields as $field) {
            if (!is_string($lookup[$field] ?? null) || $lookup[$field] === '') {
                throw BillingProblems::admissionDenied('Provider absence evidence is incomplete.');
            }
        }
        self::parseUtcMicros((string) $lookup['coverageFrom']);
        $lookup['bindingDigest'] = self::bindingDigest($binding);
        $this->verify($scope, $lookup, $binding);

        return $lookup;
    }

    public static function formatUtcMicros(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_FORMAT);
    }

    public static function parseUtcMicros(string $input): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!'.self::UTC_FORMAT, $input, new DateTimeZone('UTC'));
        if ($date === false || $date->format(self::UTC_FORMAT) !== $input) {
            throw BillingProblems::admissionDenied('Provider proof timestamp must use six UTC fractional digits.');
        }

        return $date;
    }

    /** @param array<string, mixed> $binding */
    public static function bindingDigest(array $binding): string
    {
        return 'sha256:'.hash('sha256', (new JcsCanonicalizer())->canonicalizeValue($binding, zeroFloat: true));
    }

    /** @param array<string, mixed> $certificate */
    public static function canonicalProof(array $certificate, string $bindingDigest): string
    {
        $claims = $certificate;
        unset($claims['signatureDigest']);
        $claims['bindingDigest'] = $bindingDigest;
        foreach (['coverageFrom', 'coverageThrough', 'expiresAt'] as $field) {
            $value = $claims[$field] ?? null;
            if ($value instanceof DateTimeImmutable) {
                $claims[$field] = self::formatUtcMicros($value);
            } else {
                self::parseUtcMicros((string) $value);
            }
        }
        $claims['status'] = 'certified_absent';
        $claims['schema'] = 'flexcrm.ru.provider-absence.v1';

        return (new JcsCanonicalizer())->canonicalizeValue($claims, zeroFloat: true);
    }
}
