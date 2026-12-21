<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Marketing;

use DateTimeImmutable;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

final readonly class CampaignReceiptVerifier
{
    private const VERSION = 1;
    private const DEFAULT_TTL_SECONDS = 2592000; // 30 days

    public function __construct(private ?string $secret = null) {}

    /**
     * Issue a server-signed opaque click receipt / campaign proof.
     *
     * @param array{
     *   companyId: string,
     *   campaignId: string,
     *   runId: string,
     *   campaignRecipientId: string,
     *   recipientId: string,
     *   clickReceiptId: string,
     *   simulatorEventId: string,
     *   occurredAt: string,
     *   intakeChannel?: ?string,
     *   ttlSeconds?: int
     * } $claims
     */
    public function issue(array $claims): string
    {
        $ttl = $claims['ttlSeconds'] ?? self::DEFAULT_TTL_SECONDS;
        $now = (new DateTimeImmutable('now'))->getTimestamp();
        $payload = [
            'v' => self::VERSION,
            'company_id' => strtolower($claims['companyId']),
            'campaign_id' => strtolower($claims['campaignId']),
            'run_id' => strtolower($claims['runId']),
            'campaign_recipient_id' => strtolower($claims['campaignRecipientId']),
            'recipient_id' => strtolower($claims['recipientId']),
            'click_receipt_id' => strtolower($claims['clickReceiptId']),
            'simulator_event_id' => strtolower($claims['simulatorEventId']),
            'occurred_at' => $claims['occurredAt'],
            'intake_channel' => $claims['intakeChannel'] ?? null,
            'exp' => $now + max(1, $ttl),
        ];

        $encoded = self::base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $sig = self::base64UrlEncode(hash_hmac('sha256', $encoded, $this->resolveSecret(), true));

        return 'fcr1.'.$encoded.'.'.$sig;
    }

    /**
     * Verify a server-signed campaign proof for a specific company and intake channel.
     *
     * @return array{
     *   company_id: string,
     *   campaign_id: string,
     *   run_id: string,
     *   campaign_recipient_id: string,
     *   recipient_id: string,
     *   click_receipt_id: string,
     *   simulator_event_id: string,
     *   occurred_at: string,
     *   intake_channel: ?string,
     *   exp: int
     * }
     */
    public function verify(
        string $token,
        string $expectedCompanyId,
        ?string $expectedIntakeChannel = null,
        ?DateTimeImmutable $now = null,
    ): array {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $parts[0] !== 'fcr1') {
            throw SalesProblems::fromCode('invalid_campaign_proof', 422, 'Campaign proof format is invalid.');
        }

        $expectedSig = self::base64UrlEncode(hash_hmac('sha256', $parts[1], $this->resolveSecret(), true));
        if (!hash_equals($expectedSig, $parts[2])) {
            throw SalesProblems::fromCode('invalid_campaign_proof', 422, 'Campaign proof signature is invalid.');
        }

        $raw = self::base64UrlDecode($parts[1]);
        if ($raw === null) {
            throw SalesProblems::fromCode('invalid_campaign_proof', 422, 'Campaign proof payload is malformed.');
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || ($decoded['v'] ?? null) !== self::VERSION) {
            throw SalesProblems::fromCode('invalid_campaign_proof', 422, 'Campaign proof version is unsupported.');
        }

        $required = [
            'company_id', 'campaign_id', 'run_id', 'campaign_recipient_id',
            'recipient_id', 'click_receipt_id', 'simulator_event_id', 'occurred_at', 'exp',
        ];
        foreach ($required as $field) {
            if (!array_key_exists($field, $decoded)) {
                throw SalesProblems::fromCode('invalid_campaign_proof', 422, 'Campaign proof is missing required fields.');
            }
        }

        $currentTs = ($now ?? new DateTimeImmutable('now'))->getTimestamp();
        if (!is_int($decoded['exp']) || $decoded['exp'] < $currentTs) {
            throw SalesProblems::fromCode('expired_campaign_proof', 422, 'Campaign proof has expired.');
        }

        if (strtolower((string) $decoded['company_id']) !== strtolower($expectedCompanyId)) {
            throw SalesProblems::fromCode('campaign_proof_tenant_mismatch', 404, 'Campaign proof does not belong to this company.');
        }

        $boundChannel = is_string($decoded['intake_channel'] ?? null) ? $decoded['intake_channel'] : null;
        if ($boundChannel !== null && $expectedIntakeChannel !== null && $boundChannel !== $expectedIntakeChannel) {
            throw SalesProblems::fromCode('campaign_proof_channel_mismatch', 422, 'Campaign proof intake channel mismatch.');
        }

        return [
            'company_id' => strtolower((string) $decoded['company_id']),
            'campaign_id' => strtolower((string) $decoded['campaign_id']),
            'run_id' => strtolower((string) $decoded['run_id']),
            'campaign_recipient_id' => strtolower((string) $decoded['campaign_recipient_id']),
            'recipient_id' => strtolower((string) $decoded['recipient_id']),
            'click_receipt_id' => strtolower((string) $decoded['click_receipt_id']),
            'simulator_event_id' => strtolower((string) $decoded['simulator_event_id']),
            'occurred_at' => (string) $decoded['occurred_at'],
            'intake_channel' => $boundChannel,
            'exp' => (int) $decoded['exp'],
        ];
    }

    private function resolveSecret(): string
    {
        if (is_string($this->secret) && $this->secret !== '') {
            return $this->secret;
        }
        $env = getenv('FLEXCRM_CAMPAIGN_RECEIPT_SECRET');
        if (is_string($env) && $env !== '') {
            return $env;
        }
        $appKey = getenv('APP_KEY');
        if (is_string($appKey) && $appKey !== '') {
            return $appKey;
        }

        return 'flexcrm-dev-campaign-receipt-signing-key-v1';
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): ?string
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
