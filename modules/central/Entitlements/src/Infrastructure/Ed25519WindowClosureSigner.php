<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure;

use Brick\Math\BigInteger;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Entitlements\Contracts\BillableWindowClosure;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmDeliveryEvidence;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\JoinClause;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SensitiveParameter;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Data\WindowManifest;
use Tariffler\Quotas\Delivery\DatabaseDeliveryEvidence;
use Tariffler\Quotas\Delivery\SealWindow;
use Tariffler\Quotas\Storage\StreamStore;

final readonly class Ed25519WindowClosureSigner implements BillableWindowClosure
{
    public function __construct(
        private CentralDatabase $database,
        private StreamStore $streams,
        private FlexCrmDeliveryEvidence $delivery,
        private Repository $config,
        private JcsCanonicalizer $jcs,
    ) {}

    public function close(
        string $spaceId,
        string $windowId,
        string $installationRef,
        string $sellerRef,
        string $environment,
        string $sourceRef,
        DateTimeImmutable $now,
        ?int $generation = null,
    ): ?array {
        $db = $this->database->verified();
        if ($db->transactionLevel() !== 0 || $db->getConfig('username') !== 'cp_worker') {
            throw new LogicException('Billable windows can only be sealed by the central worker at transaction level zero.');
        }
        if ($spaceId !== $this->config->get('tariffler.space_id') || $installationRef === '') {
            throw new LogicException('The billable feed destination is not configured for this worker.');
        }
        $stream = $db->table('entitlements.trf_stream_windows')->useWritePdo()
            ->where(['space_id' => $spaceId, 'id' => $windowId, 'environment' => $environment])
            ->whereRaw("pg_catalog.jsonb_extract_path_text(seller_ref, 'external_id') = ?", [$sellerRef])
            ->whereRaw("pg_catalog.jsonb_extract_path_text(billium_source_ref, 'external_id') = ?", [$sourceRef])
            ->first(['starts_at', 'ends_at']);
        if ($stream === null) {
            throw new LogicException('The billable window does not belong to this destination.');
        }

        $rangeStart = new DateTimeImmutable($stream->starts_at);
        $rangeEnd = new DateTimeImmutable($stream->ends_at);
        $completeAt = $rangeEnd->modify('+900 seconds');
        if ($now < $completeAt || $this->openDispatchingCount($db, $stream->starts_at, $stream->ends_at) !== 0) {
            return null;
        }
        $ackMode = $this->config->get('tariffler.billable_feed_ack', 'v2');
        if ($ackMode !== 'v2' && $ackMode !== 'legacy') {
            throw new InvalidArgumentException('Unsupported BillableFeed acknowledgement mode.');
        }
        $scope = new FeedScope(
            $spaceId,
            $installationRef,
            new Ref(
                (string) $this->config->get('tariffler.seller_namespace', 'flexcrm'),
                (string) $this->config->get('tariffler.seller_type', 'seller'),
                $sellerRef,
            ),
            $environment,
            new Ref(
                (string) $this->config->get('tariffler.billium_source_namespace', 'flexcrm'),
                (string) $this->config->get('tariffler.billium_source_type', 'source'),
                $sourceRef,
            ),
        );
        $evidence = $ackMode === 'v2'
            ? new DatabaseDeliveryEvidence($this->streams, $scope)
            : $this->delivery;
        $manifest = $generation === null ? (new SealWindow($this->streams, $evidence))->seal($spaceId, $windowId)->manifest
            : $this->historicalManifest($db, $spaceId, $windowId, $generation);
        if ($manifest === null || $this->openDispatchingCount($db, $stream->starts_at, $stream->ends_at) !== 0) {
            return null;
        }

        $utc = new DateTimeZone('UTC');
        $proof = [
            'event_type' => 'metering.usage.window_closed',
            'space_id' => $spaceId,
            'window_id' => $windowId,
            'installation_ref' => $installationRef,
            'seller_ref' => $sellerRef,
            'environment' => $environment,
            'source_ref' => $sourceRef,
            'range_start' => $rangeStart->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
            'range_end' => $rangeEnd->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
            'complete_at' => $completeAt->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
            'generation' => $manifest->generation,
            'producer_seq_watermark' => $manifest->outThrough,
            'fact_count' => $manifest->billsCount,
            'manifest_digest' => $manifest->digest,
            'prior_manifest_digest' => $manifest->priorDigest,
        ];
        if ($manifest->zeroBillable) {
            if ($manifest->billsCount !== '0' || $manifest->outThrough !== '0') {
                throw new LogicException('The empty Tariffler manifest is inconsistent.');
            }
            $proof['empty_window_proof_digest'] = hash('sha256', "tariffler:empty-window:v1\0".$this->canonical($proof));
        } else {
            $proof['facts_merkle_digest'] = $this->merkleDigest(
                $db,
                $spaceId,
                $windowId,
                $manifest->outThrough,
                $ackMode === 'v2' ? $scope->digest() : null,
            );
        }

        $key = $db->table('entitlements.cp_signing_keys')->useWritePdo()->where('purpose', 'billable_feed')
            ->where('status', 'active')->whereNull('retired_at')->whereRaw('activated_at <= pg_catalog.now()')
            ->first(['key_id', 'public_key_hex']);
        if ($key === null) {
            throw new RuntimeException('An active billable feed key is required.');
        }

        $mount = new FileSecrets((string) $this->config->get('tariffler.billable_feed_keys_dir', '/run/secrets/central/billable-feed-ed25519'));
        $ring = json_decode($this->jcs->canonicalize($mount->read('keys.json'), zeroFloat: true), false, flags: JSON_THROW_ON_ERROR);
        $encoded = $ring->keys->{$key->key_id} ?? null;
        if (($ring->active ?? null) !== $key->key_id || !is_string($encoded)) {
            throw new RuntimeException('The active billable feed key is missing from the secret mount.');
        }

        return $this->sign($proof, $key->key_id, $key->public_key_hex, $encoded);
    }

    /** @param array<string, mixed> $proof */
    public function sign(array $proof, string $keyId, string $publicKeyHex, #[SensitiveParameter] string $encodedSeed): array
    {
        $seed = base64_decode($encodedSeed, true);
        if ($seed === false || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            if (is_string($seed)) {
                sodium_memzero($seed);
            }
            throw new RuntimeException('Invalid billable feed signing seed.');
        }
        try {
            $pair = sodium_crypto_sign_seed_keypair($seed);
        } finally {
            sodium_memzero($seed);
        }
        try {
            if (!hash_equals($publicKeyHex, bin2hex(sodium_crypto_sign_publickey($pair)))) {
                throw new RuntimeException('The mounted billable feed key differs from the registry.');
            }
            $secret = sodium_crypto_sign_secretkey($pair);
            try {
                $payload = $this->canonical(array_replace($proof, ['key_id' => $keyId]));
                return ['payload_jcs' => $payload, 'signature_ed25519' => bin2hex(sodium_crypto_sign_detached($payload, $secret))];
            } finally {
                sodium_memzero($secret);
            }
        } finally {
            sodium_memzero($pair);
        }
    }

    private function historicalManifest(PostgresConnection $db, string $space, string $window, int $generation): ?WindowManifest
    {
        $row = $db->table('entitlements.trf_window_manifests')->useWritePdo()
            ->where(['space_id' => $space, 'window_id' => $window, 'generation' => $generation])->first();

        return $row === null ? null : StreamStore::manifest($row);
    }

    private function openDispatchingCount(PostgresConnection $db, string $start, string $end): int
    {
        // Tariffler commercial windows may span multiple accounts. Check the whole time range.
        return $db->table('ai_metering.cllm_metering_records')->useWritePdo()->where('state', 'dispatching')
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)->count();
    }

    private function merkleDigest(PostgresConnection $db, string $space, string $window, string $through, ?string $scopeDigest = null): string
    {
        $position = BigInteger::zero();
        $branches = [];
        if ($scopeDigest !== null) {
            $rows = $db->table('entitlements.trf_outbox as o')->useWritePdo()
                ->leftJoin('entitlements.trf_delivery_receipts as r', static function (JoinClause $join) use ($scopeDigest): void {
                    $join->on('r.space_id', '=', 'o.space_id')
                        ->on('r.outbox_id', '=', 'o.id')
                        ->where('r.scope_digest', '=', $scopeDigest);
                })
                ->where(['o.space_id' => $space, 'o.window_id' => $window])->where('o.out_seq', '<=', $through)
                ->select([
                    'o.out_seq',
                    'o.digest',
                    'r.committed_digest as ack_digest',
                    'r.receipt_ref as ack_receipt',
                    'r.conflicted as ack_conflicted',
                ])
                ->orderBy('o.out_seq')->cursor();
        } else {
            $rows = $db->table('entitlements.trf_outbox')->useWritePdo()
                ->where(['space_id' => $space, 'window_id' => $window])->where('out_seq', '<=', $through)
                ->select(['out_seq', 'digest', 'ack_digest', 'ack_receipt', 'ack_conflicted'])->orderBy('out_seq')->cursor();
        }
        foreach ($rows as $row) {
            $position = $position->plus(1);
            if ((string) $position !== (string) $row->out_seq || $row->ack_conflicted !== false || $row->ack_receipt === null
                || !is_string($row->ack_digest) || !hash_equals((string) $row->digest, $row->ack_digest)
                || preg_match('/\A[0-9a-f]{64}\z/', (string) $row->digest) !== 1) {
                throw new LogicException('The sealed Tariffler outbox has a gap or a divergent receipt.');
            }
            $node = hash('sha256', "\0".hex2bin((string) $row->digest), true);
            $level = 0;
            while (isset($branches[$level])) {
                $node = hash('sha256', "\1".$branches[$level].$node, true);
                unset($branches[$level++]);
            }
            $branches[$level] = $node;
        }
        if ((string) $position !== $through || $branches === []) {
            throw new LogicException('The sealed Tariffler outbox does not match its watermark.');
        }
        ksort($branches, SORT_NUMERIC);
        $root = array_shift($branches);
        foreach ($branches as $branch) {
            $root = hash('sha256', "\1".$branch.$root, true);
        }

        return bin2hex($root);
    }

    /** @param array<string, mixed> $value */
    private function canonical(array $value): string
    {
        return $this->jcs->canonicalize(json_encode($value, JSON_THROW_ON_ERROR), zeroFloat: true);
    }
}
