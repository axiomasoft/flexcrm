<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Infrastructure\Persistence;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\IdempotencyKeyStore;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 adapter of `entities.idempotency_keys` (account-scoped InitPlan RLS).
 *
 * One round trip both claims a fresh key and row-locks an existing one:
 * `INSERT ... ON CONFLICT (account_scope, idempotency_key) DO SELECT FOR UPDATE RETURNING ...,
 * (old.idempotency_key IS NULL) AS is_new`. A replay must carry the identical RFC 8785 JCS hash, otherwise
 * `entities.idempotency_payload_mismatch` (409). Expired receipts are recycled under the same row lock.
 */
final readonly class PgIdempotencyKeyStore implements IdempotencyKeyStore
{
    public const string CLAIM_SQL = <<<'SQL'
        INSERT INTO entities.idempotency_keys AS k (account_scope, idempotency_key, request_jcs_hash, expires_at)
        VALUES (?::uuid, ?, pg_catalog.decode(?, 'hex'), pg_catalog.clock_timestamp() + pg_catalog.make_interval(secs => ?::double precision))
        ON CONFLICT (account_scope, idempotency_key) DO SELECT FOR UPDATE
        RETURNING pg_catalog.encode(k.request_jcs_hash, 'hex') AS request_jcs_hash,
                  k.response_payload::text AS response_payload,
                  k.status_code,
                  (k.expires_at <= pg_catalog.clock_timestamp()) AS expired,
                  (old.idempotency_key IS NULL) AS is_new
        SQL;

    private const string HASH_PATTERN = '/^[0-9a-f]{64}$/D';

    private const string KEY_PATTERN = '/^[A-Za-z0-9._:\-]{1,255}$/D';

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private const int MAX_TTL_SECONDS = 2_592_000;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
    ) {}

    public function claim(string $accountScope, string $idempotencyKey, string $requestJcsSha256Hex, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): array
    {
        self::assertArguments($accountScope, $idempotencyKey);
        if (preg_match(self::HASH_PATTERN, $requestJcsSha256Hex) !== 1) {
            throw self::invalid('request_jcs_hash must be a lowercase hex SHA-256 digest.');
        }
        if ($ttlSeconds < 1 || $ttlSeconds > self::MAX_TTL_SECONDS) {
            throw self::invalid(sprintf('Idempotency TTL must be within 1..%d seconds.', self::MAX_TTL_SECONDS));
        }

        $db = $this->connection();
        $row = $db->selectOne(self::CLAIM_SQL, [$accountScope, $idempotencyKey, $requestJcsSha256Hex, $ttlSeconds], false);
        if (! is_object($row)) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'entities.idempotency_store_unavailable',
                detail: 'The idempotency receipt could not be claimed.',
                retryable: true,
            );
        }

        if (self::bool($row->is_new ?? false)) {
            return ['is_new' => true, 'status_code' => null, 'response_payload' => null];
        }

        if (self::bool($row->expired ?? false)) {
            // The receipt TTL elapsed: recycle the row we already hold FOR UPDATE.
            $db->update(
                'UPDATE entities.idempotency_keys
                    SET request_jcs_hash = pg_catalog.decode(?, \'hex\'), response_payload = NULL, status_code = NULL,
                        expires_at = pg_catalog.clock_timestamp() + pg_catalog.make_interval(secs => ?::double precision),
                        created_at = pg_catalog.clock_timestamp()
                  WHERE account_scope = ?::uuid AND idempotency_key = ?',
                [$requestJcsSha256Hex, $ttlSeconds, $accountScope, $idempotencyKey],
            );

            return ['is_new' => true, 'status_code' => null, 'response_payload' => null];
        }

        if (! hash_equals(strtolower((string) ($row->request_jcs_hash ?? '')), $requestJcsSha256Hex)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'entities.idempotency_payload_mismatch',
                detail: 'The idempotency key was already used with a different request payload.',
                httpStatusOverride: 409,
            );
        }

        $payload = null;
        if (isset($row->response_payload) && $row->response_payload !== '') {
            $decoded = json_decode((string) $row->response_payload, true, 64, JSON_THROW_ON_ERROR);
            $payload = is_array($decoded) ? $decoded : null;
        }

        return [
            'is_new' => false,
            'status_code' => isset($row->status_code) ? (int) $row->status_code : null,
            'response_payload' => $payload,
        ];
    }

    public function complete(string $accountScope, string $idempotencyKey, int $statusCode, array $responsePayload): void
    {
        self::assertArguments($accountScope, $idempotencyKey);
        if ($statusCode < 200 || $statusCode > 599) {
            throw self::invalid('status_code must be within 200..599.');
        }

        $updated = $this->connection()->update(
            'UPDATE entities.idempotency_keys SET response_payload = ?::jsonb, status_code = ?
              WHERE account_scope = ?::uuid AND idempotency_key = ? AND response_payload IS NULL',
            [
                json_encode($responsePayload === [] ? (object) [] : $responsePayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $statusCode,
                $accountScope,
                $idempotencyKey,
            ],
        );
        if ($updated !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'entities.idempotency_receipt_lost',
                detail: 'The idempotency receipt is missing or was already completed.',
            );
        }
    }

    private static function assertArguments(string $accountScope, string $idempotencyKey): void
    {
        if (preg_match(self::UUID_PATTERN, $accountScope) !== 1) {
            throw self::invalid('account_scope must be a canonical lowercase UUID.');
        }
        if (preg_match(self::KEY_PATTERN, $idempotencyKey) !== 1) {
            throw self::invalid('Idempotency keys must be 1..255 URL-safe characters.');
        }
    }

    private static function invalid(string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'entities.validation_failed',
            detail: $detail,
        );
    }

    private static function bool(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
