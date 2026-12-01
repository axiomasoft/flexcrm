<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Payment;

use Billium\Execution\Contracts\ProviderAbsenceVerifier;
use Billium\Execution\Data\AbsenceCertificate;
use Billium\Execution\Data\FrozenBinding;
use Billium\Execution\Internal\Authority\AuthorityClaims;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\SaasBilling\Domain\BillingAdmissionDeniedException;
use Psr\Clock\ClockInterface;

final readonly class UtcMicrosProviderAbsenceVerifier implements ProviderAbsenceVerifier
{
    private const string UTC_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    public function __construct(private FileSecretsMerchantCredentialsAdapter $credentials, private ClockInterface $clock) {}

    public function verify(AbsenceCertificate $certificate, FrozenBinding $binding): void
    {
        $this->credentials->assertAdmitted($binding->scope);
        if ($certificate->binding != $binding || $certificate->expiresAt <= $this->clock->now()
            || $certificate->coverageThrough >= $certificate->expiresAt
            || $certificate->coverageThrough > $this->clock->now()) {
            throw new BillingAdmissionDeniedException('Provider absence proof lies outside the frozen binding or coverage window.');
        }
        $key = $this->credentials->proofKey($binding->scope, $binding->merchantRevisionRef, $binding->merchantAccountRef, 'absence');
        if (!hash_equals(hash_hmac('sha256', self::canonicalProof($certificate), $key), $certificate->signatureDigest)) {
            throw new BillingAdmissionDeniedException('Provider absence proof HMAC does not verify.');
        }
    }

    /** @param array<string, mixed>|null $lookup Authenticated provider response, or null for transport failure. */
    public function fromLookup(int $httpStatus, ?array $lookup, FrozenBinding $binding, string $providerReference): ?AbsenceCertificate
    {
        if ($httpStatus !== 200 || ($lookup['status'] ?? null) !== 'certified_absent'
            || ($lookup['providerReference'] ?? null) !== $providerReference) {
            return null;
        }
        $fields = ['certificateRef', 'providerNamespace', 'providerCompletenessWatermark', 'coverageFrom', 'coverageThrough',
            'closedDispatchManifestDigest', 'retirementProofDigest', 'egressFenceRef', 'qualificationEvidenceRef',
            'issuerRef', 'signatureDigest', 'expiresAt'];
        foreach ($fields as $field) {
            if (!is_string($lookup[$field] ?? null) || $lookup[$field] === '') {
                throw new BillingAdmissionDeniedException('Provider absence evidence is incomplete.');
            }
        }
        $certificate = new AbsenceCertificate($lookup['certificateRef'], $binding, $providerReference,
            $lookup['providerNamespace'], $lookup['providerCompletenessWatermark'], self::parseUtcMicros($lookup['coverageFrom']),
            self::parseUtcMicros($lookup['coverageThrough']), $lookup['closedDispatchManifestDigest'], $lookup['retirementProofDigest'],
            $lookup['egressFenceRef'], $lookup['qualificationEvidenceRef'], $lookup['issuerRef'], $lookup['signatureDigest'],
            self::parseUtcMicros($lookup['expiresAt']));
        $this->verify($certificate, $binding);

        return $certificate;
    }

    public static function formatUtcMicros(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_FORMAT);
    }

    public static function parseUtcMicros(string $input): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!'.self::UTC_FORMAT, $input, new DateTimeZone('UTC'));
        if ($date === false || $date->format(self::UTC_FORMAT) !== $input) {
            throw new BillingAdmissionDeniedException('Provider proof timestamp must use six UTC fractional digits.');
        }

        return $date;
    }

    public static function canonicalProof(AbsenceCertificate $certificate): string
    {
        $claims = get_object_vars($certificate);
        unset($claims['signatureDigest']);
        $claims['binding'] = AuthorityClaims::bindingDigest($certificate->binding);
        foreach (['coverageFrom', 'coverageThrough', 'expiresAt'] as $field) {
            $claims[$field] = self::formatUtcMicros($claims[$field]);
        }
        $claims['status'] = 'certified_absent';
        $claims['schema'] = 'flexcrm.ru.provider-absence.v1';

        return (new JcsCanonicalizer())->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR), zeroFloat: true);
    }
}
