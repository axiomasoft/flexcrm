<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Infrastructure;

use ControLLM\Contracts\Data\{ModelSpec, RateCardSnapshot, SignedRateCardSnapshot};
use ControLLM\Contracts\Signing\Ed25519SnapshotVerifier;
use DateTimeImmutable;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\{OfficePrincipal, OfficeRateCard};
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class SignedOfficeRateCard implements OfficeRateCard
{
    public function __construct(private FileSecrets $files, private JcsCanonicalizer $jcs) {}

    public function verifiedSnapshot(OfficePrincipal $principal, string $connection): RateCardSnapshot
    {
        $model = config('vaulter-ai.rate_cards.'.$connection);
        if (!is_array($model)) {
            throw new AccessDeniedHttpException('office_rate_card_unavailable');
        }
        try {
            $data = json_decode($this->jcs->canonicalize($this->files->read($model['file']), zeroFloat: true), true, flags: JSON_THROW_ON_ERROR);
            $snapshot = new SignedRateCardSnapshot(
                $data['issuer_id'], $data['issuer_key_id'], new DateTimeImmutable($data['issued_at']),
                new DateTimeImmutable($data['valid_until']), $data['snapshot_sha256'],
                $data['canonical_snapshot_json'], $data['signature_base64'],
            );
            $verifier = new Ed25519SnapshotVerifier([$model['issuer'] => [$model['key_id'] => $model['public_key']]]);

            return $verifier->verify($snapshot, new ModelSpec($model['provider'], $model['model']),
                $model['currency'], $model['credit_scale'], new DateTimeImmutable());
        } catch (\Exception | \TypeError) {
            throw new AccessDeniedHttpException('office_rate_card_unavailable');
        }
    }
}
