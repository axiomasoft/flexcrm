<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Infrastructure\Proxyma;

use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use Illuminate\Database\PostgresConnection;
use RuntimeException;

final readonly class WebhookDeliveryRepository
{
    private const TABLE = 'ai_pxm.webhook_delivery_receipts';

    public function __construct(private PostgresConnection $db) {}

    /** @return array<string, mixed>|null */
    public function existing(string $tenant, string $delivery, string $key, string $digest): ?array
    {
        $row = $this->db->table(self::TABLE)->useWritePdo()->where('tenant_key', $tenant)->where('idempotency_key', $key)->first();
        if ($row === null) {
            return null;
        }
        $normalized = self::normalizeDigest($digest);
        if ($row->delivery_id !== $delivery || !hash_equals($row->request_digest, $normalized)) {
            throw new WireError('idempotency_conflict', 409, 'The webhook key already binds another request.');
        }
        if ($row->receipt === null) {
            throw new WireError('webhook_delivery_unknown', 503, 'The existing attempt has an unconfirmed outcome.', true);
        }
        $receipt = json_decode($row->receipt, true, flags: JSON_THROW_ON_ERROR);
        if (($receipt['redirect_denied'] ?? false) === true) {
            throw new WireError('destination_forbidden', 422, 'Webhook redirects are forbidden.');
        }
        return ['replayed' => true] + $receipt;
    }

    /** @return array<string, mixed>|null */
    public function claim(string $tenant, string $delivery, string $key, WireCall $call, string $subscription, string $fingerprint): ?array
    {
        return $this->db->transaction(function () use ($tenant, $delivery, $key, $call, $subscription, $fingerprint): ?array {
            if ($this->db->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))',
                ['proxyma:webhook:'.$tenant.':'.$delivery], false) !== true) {
                throw new WireError('command_in_progress', 409, 'The webhook is already being claimed.', true, 1);
            }
            $known = $this->existing($tenant, $delivery, $key, $call->inputHash->value);
            if ($known !== null) {
                return $known;
            }
            $last = $this->db->table(self::TABLE)->useWritePdo()->where('tenant_key', $tenant)->where('delivery_id', $delivery)
                ->orderByDesc('created_at')->orderByDesc('idempotency_key')->first();
            if ($last !== null) {
                if (!hash_equals($last->delivery_digest, $fingerprint)) {
                    throw new WireError('delivery_conflict', 409, 'The delivery ID already binds another payload.');
                }
                if ($last->receipt === null) {
                    throw new WireError('webhook_delivery_unknown', 503, 'The preceding attempt has an unconfirmed outcome.', true);
                }
                $receipt = json_decode($last->receipt, true, flags: JSON_THROW_ON_ERROR);
                if (($receipt['redirect_denied'] ?? false) === true) {
                    throw new WireError('destination_forbidden', 422, 'Webhook redirects are forbidden.');
                }
                if ($receipt['http_status'] !== 429 && $receipt['http_status'] < 500) {
                    return ['replayed' => true] + $receipt;
                }
            }

            $this->db->table(self::TABLE)->insert([
                'tenant_key' => $tenant, 'delivery_id' => $delivery, 'idempotency_key' => $key,
                'request_digest' => self::normalizeDigest($call->inputHash->value), 'delivery_digest' => $fingerprint,
            ]);
            $scope = 'webhook-subscription:'.$subscription;
            $this->db->table('ai_pxm.pxm_budgets')->insertOrIgnore([
                'tenant_key' => $tenant, 'scope_key' => $scope, 'emission_interval_us' => 1_000_000,
                'burst' => 1, 'max_inflight' => 1, 'mandatory' => true,
            ]);
            $reserved = $this->db->affectingStatement(<<<'SQL'
                UPDATE ai_pxm.pxm_budgets
                SET tat = GREATEST(tat, statement_timestamp()) + emission_interval_us * interval '1 microsecond',
                    send_tat = GREATEST(send_tat, statement_timestamp()) + emission_interval_us * interval '1 microsecond'
                WHERE tenant_key = ? AND scope_key = ?
                  AND GREATEST(tat, send_tat) <= statement_timestamp()
                  AND (cooldown_until IS NULL OR cooldown_until <= statement_timestamp())
                SQL, [$tenant, $scope]);
            if ($reserved !== 1) {
                throw new WireError('webhook_rate_limited', 429, 'The subscription rate limit is active.', true, 1);
            }
            return null;
        });
    }

    public function revoke(string $tenant, string $key, bool $beforeSend): void
    {
        if ($beforeSend) {
            $this->db->table(self::TABLE)->where('tenant_key', $tenant)->where('idempotency_key', $key)
                ->whereNull('receipt')->delete();
        }
    }

    /** @param array<string, mixed> $receipt */
    public function complete(string $tenant, string $key, array $receipt): void
    {
        if ($this->db->table(self::TABLE)->where('tenant_key', $tenant)->where('idempotency_key', $key)
            ->whereNull('receipt')->update(['receipt' => json_encode($receipt, JSON_THROW_ON_ERROR)]) !== 1) {
            throw new RuntimeException('The durable webhook receipt could not be recorded.');
        }
    }

    private static function normalizeDigest(string $digest): string
    {
        return str_starts_with($digest, 'jcs-sha256-v1:') ? substr($digest, 14) : $digest;
    }
}
