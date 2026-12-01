<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure\Catalogs;

use Closure;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final class ConstructionNormativeMountRegistrar
{
    public const CODES = ['mnt_rf_421pr_2026', 'mnt_rf_812_774_2026', 'mnt_rf_fsnb2022_gesn', 'mnt_rf_snip_gost'];
    private const ULIDS = ['remote_catalog_tenant_ulid', 'remote_catalog_kb_ulid', 'pinned_snapshot_ulid'];

    /** Verify every pinned manifest before the caller enters the AI tenant write transaction. */
    public function verify(array $pins, Closure $verifyMount): array
    {
        if (count($pins) !== count(self::CODES)) {
            throw new RuntimeException('Construction requires all normative catalog pins.');
        }
        $mounts = [];
        foreach (self::CODES as $code) {
            $mounts[$code] = $this->verifiedPin($code, $pins[$code] ?? [], $verifyMount);
        }
        return $mounts;
    }

    /** Call in the verified AI tenant transaction with the enabled slot and verified pins. */
    public function register(ConnectionInterface $db, string $companyId, array $verifiedMounts): void
    {
        if ($db->transactionLevel() < 1 || array_keys($verifiedMounts) !== self::CODES
            || $db->scalar("SELECT current_setting('flexcrm.company_id')") !== $companyId) {
            throw new RuntimeException('A company-scoped transaction and verified catalog pins are required.');
        }
        $mounts = [];
        foreach ($verifiedMounts as $code => $pin) {
            $mounts[] = [
                'company_id' => $companyId, 'catalog_code' => $code, 'state' => 'active',
                'tariff_feature_key' => 'vert.construction.enabled', 'max_disclosure_mode' => 'snippet',
                'revoked_at' => null,
            ] + $pin;
        }
        $db->table('ai.ai_catalog_mounts')->upsert($mounts, ['company_id', 'catalog_code'],
            [...self::ULIDS, 'manifest_digest', 'state', 'revoked_at']);
    }

    /**
     * The loader reads company-scoped mount metadata. The search port uses the
     * central read-only catalog connection and the exact verified snapshot pins.
     */
    public function search(string $query, Closure $slotEnabled, Closure $loadMounts, Closure $verifyMount,
        Closure $searchReadOnly): array
    {
        if ($slotEnabled('app:construction', 'vert.construction.enabled') !== true) {
            throw new RuntimeException('Construction catalogs are unavailable.');
        }
        if (trim($query) === '' || strlen($query) > 4096) {
            throw new \InvalidArgumentException('Invalid normative search query.');
        }
        $mounts = [];
        foreach ($loadMounts(self::CODES) as $code => $pin) {
            if (in_array($code, self::CODES, true) && ($pin['state'] ?? null) === 'active') {
                $mounts[$code] = $this->verifiedPin($code, $pin, $verifyMount);
            }
        }
        return $mounts === [] ? [] : $searchReadOnly('flexcrm_catalogs', $mounts, $query);
    }

    private function verifiedPin(string $code, array $pin, Closure $verifyMount): array
    {
        $result = [];
        foreach (self::ULIDS as $key) {
            if (!is_string($pin[$key] ?? null) || !preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $pin[$key])) {
                throw new RuntimeException('Invalid normative catalog mount.');
            }
            $result[$key] = $pin[$key];
        }
        $digest = $pin['manifest_digest'] ?? null;
        if (!is_string($digest) || !preg_match('/\A[0-9a-f]{64}\z/', $digest)
            || $verifyMount($code, $result + ['manifest_digest' => $digest]) !== true) {
            throw new RuntimeException('Normative catalog manifest verification failed.');
        }
        return $result + ['manifest_digest' => $digest];
    }
}
