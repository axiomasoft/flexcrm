<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain;

use FlexChassis\Wire\WireError;

final class ComplianceLnaGuard
{
    public function validate(array $settings): void
    {
        if (!($settings['geo_ip_control_enabled'] ?? false)) {
            return;
        }
        foreach (['lna_policy_version', 'lna_document_ref', 'lna_disclaimer_accepted_by',
            'lna_disclaimer_accepted_at', 'rkn_notification_confirmed_at'] as $field) {
            if (!isset($settings[$field]) || trim((string) $settings[$field]) === '') {
                throw new WireError('att.compliance.lna_required', 422, 'All LNA artifacts are required.');
            }
        }
    }

    public function verdict(?object $settings, ?object $ack): string
    {
        if (!($settings?->geo_ip_control_enabled ?? false)) {
            return 'disabled';
        }

        return $ack === null || $ack->revoked_at !== null || $ack->lna_policy_version !== $settings->lna_policy_version
            ? 'skipped_no_ack' : 'acknowledged';
    }

    public function encrypt(int $latitudeE7, int $longitudeE7, string $key, string $company, string $session): array
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            json_encode([$latitudeE7, $longitudeE7], JSON_THROW_ON_ERROR), $company.':'.$session, $nonce, $key,
        );

        return ['raw_geo_nonce' => '\\x'.bin2hex($nonce), 'raw_geo_ciphertext' => '\\x'.bin2hex($ciphertext)];
    }
}
