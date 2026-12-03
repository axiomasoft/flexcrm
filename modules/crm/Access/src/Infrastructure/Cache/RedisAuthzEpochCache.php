<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Cache;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\Access\Domain\ValueObjects\AuthzContextToken;
use FlexCrm\Modules\Access\Domain\ValueObjects\EpochVector;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FourEpochCacheKeySaltProvider;
use Illuminate\Redis\Connections\Connection;
use RuntimeException;
use Throwable;

/**
 * Redis Cluster 4-epoch authorization cache bound to single hash-tag `{authz:<accountId>}` (`ADR-N16`, `S05 §2.2`, `S11`).
 *
 * Guarantees:
 * - Every key for an account shares hash-tag `{authz:<accountId>}` (zero `CROSSSLOT` errors in Redis Cluster).
 * - Atomic 1-RTT `EVALSHA_RO` read (`read_authz_context.lua`) with Ed25519 signature verification.
 * - O(1) monotonic post-commit invalidation (`bump_epoch_monotonic.lua`, zero `KEYS`/`SCAN`/`DEL` storms).
 * - Strict fail-closed Wire fallback (`POST /internal/v1/crm/access/evaluate-batch`) -> `503 access.authority_unavailable`.
 */
final class RedisAuthzEpochCache
{
    public const int DEFAULT_CONTEXT_TTL_SECONDS = 300;
    public const string WIRE_EVALUATE_BATCH_PATH = '/internal/v1/crm/access/evaluate-batch';
    public const string WIRE_EVALUATE_BATCH_OPERATION = 'crm.access.evaluate_batch';

    private readonly string $readLuaSource;
    private readonly string $readLuaSha1;
    private readonly string $bumpLuaSource;
    private readonly string $bumpLuaSha1;

    /**
     * @param ?Closure(array<string, mixed>, WireDeadlineBudget): array<string, mixed> $wireEvaluateBatchFallback
     * @param ?Closure(string, string, string, string): ?WireContext $wireContextResolver
     * @param ?Closure(): void $transactionGuard
     */
    public function __construct(
        private readonly Connection $redis,
        private readonly ?WireClient $wireClient = null,
        private readonly ?Closure $wireEvaluateBatchFallback = null,
        ?string $luaDirectory = null,
        private readonly ?Closure $wireContextResolver = null,
        private readonly ?Closure $transactionGuard = null,
        private readonly ?JcsCanonicalizer $canonicalizer = null,
    ) {
        $dir = $luaDirectory ?? __DIR__.'/Lua';
        $readScript = file_get_contents($dir.'/read_authz_context.lua');
        $bumpScript = file_get_contents($dir.'/bump_epoch_monotonic.lua');

        if (!is_string($readScript) || $readScript === '' || !is_string($bumpScript) || $bumpScript === '') {
            throw new RuntimeException('Unable to load Redis 4-epoch Lua scripts.');
        }

        $this->readLuaSource = $readScript;
        $this->readLuaSha1 = sha1($readScript);
        $this->bumpLuaSource = $bumpScript;
        $this->bumpLuaSha1 = sha1($bumpScript);
    }

    public static function hashTag(string $accountId): string
    {
        return sprintf('{authz:%s}', $accountId);
    }

    public static function epochsHashKey(string $accountId): string
    {
        return self::hashTag($accountId).':epochs';
    }

    public static function contextTokenKey(
        string $accountId,
        string $companyId,
        string $actorId,
        string $activeRoleId,
        EpochVector $epochs,
    ): string {
        return sprintf(
            '%s:ctx:%s:%s:%s:%d:%d:%d:%d',
            self::hashTag($accountId),
            $companyId,
            $actorId,
            $activeRoleId,
            $epochs->revEpoch,
            $epochs->policyEpoch,
            $epochs->roleEpoch,
            $epochs->appSeatEpoch,
        );
    }

    public static function azguardPermissionSetKey(
        string $accountId,
        string $panel,
        string $actorId,
        string $companyId,
        string $activeRoleId,
        EpochVector $epochs,
    ): string {
        return FourEpochCacheKeySaltProvider::permissionSetCacheKey(
            $accountId,
            $panel,
            $actorId,
            $companyId,
            $activeRoleId,
            $epochs,
        );
    }

    /**
     * Extracts the Redis Cluster hash-tag `{...}` from a key for slot-colocation assertions.
     */
    public static function extractHashTag(string $key): ?string
    {
        $start = strpos($key, '{');
        if ($start === false) {
            return null;
        }
        $end = strpos($key, '}', $start + 1);
        if ($end === false || $end === $start + 1) {
            return null;
        }

        return substr($key, $start + 1, $end - $start - 1);
    }

    public function readScriptSha1(): string
    {
        return $this->readLuaSha1;
    }

    public function bumpScriptSha1(): string
    {
        return $this->bumpLuaSha1;
    }

    /**
     * Executes 1-RTT `EVALSHA_RO` on `{authz:<accountId>}:epochs` + `:ctx:...` and verifies Ed25519 signature.
     *
     * @return array{epochs: EpochVector, token: AuthzContextToken}|null Null on CACHE_MISS
     */
    public function readAuthzContext(
        string $accountId,
        string $companyId,
        string $actorId,
        string $activeRoleId,
        string $ed25519PublicKey,
        ?int $nowTimestamp = null,
    ): ?array {
        $epochsKey = self::epochsHashKey($accountId);
        $raw = $this->evalShaReadOnly(
            $this->readLuaSha1,
            $this->readLuaSource,
            [$epochsKey],
            [$accountId, $companyId, $actorId, $activeRoleId],
        );

        if (!is_array($raw) || ($raw[0] ?? null) !== 'HIT' || count($raw) < 7) {
            return null;
        }

        $epochs = new EpochVector(
            revEpoch: (int) $raw[1],
            policyEpoch: (int) $raw[2],
            roleEpoch: (int) $raw[3],
            appSeatEpoch: (int) $raw[4],
            catalogHash: (string) $raw[5],
        );

        $tokenString = (string) $raw[6];
        $verified = AuthzContextToken::verifyAndDecode($tokenString, $ed25519PublicKey, $nowTimestamp);

        // Fail-closed binding verification: token claims must match the exact Redis lookup coordinates.
        if ($verified->accountId !== $accountId
            || $verified->companyId !== $companyId
            || $verified->actorId !== $actorId
            || $verified->activeRoleId !== $activeRoleId
            || !$verified->epochs->equals($epochs)) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'access.context_token_binding_mismatch',
                detail: 'Verified AuthzContextToken claims do not match the requested slot coordinates.',
            );
        }

        return [
            'epochs' => $epochs,
            'token' => $verified,
        ];
    }

    /**
     * Writes a signed `AuthzContextToken` snapshot under `{authz:<accountId>}:ctx:...` with bounded TTL (`300s`).
     */
    public function writeAuthzContext(
        AuthzContextToken $token,
        int $ttlSeconds = self::DEFAULT_CONTEXT_TTL_SECONDS,
    ): string {
        $key = self::contextTokenKey(
            $token->accountId,
            $token->companyId,
            $token->actorId,
            $token->activeRoleId,
            $token->epochs,
        );

        $this->redis->command('SET', [$key, $token->toString(), 'EX', max(1, $ttlSeconds)]);

        return $key;
    }

    /**
     * Post-commit O(1) monotonic epoch bump (`MAX(old, new)`) inside `{authz:<accountId>}:epochs`.
     */
    public function bumpEpochMonotonic(
        string $accountId,
        string $field,
        int $newEpoch,
        ?string $catalogHash = null,
    ): int {
        if ($newEpoch < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.invalid_epoch_value',
                detail: 'Epoch value must be >= 1.',
            );
        }

        $epochsKey = self::epochsHashKey($accountId);
        $result = $this->evalShaWrite(
            $this->bumpLuaSha1,
            $this->bumpLuaSource,
            [$epochsKey],
            [$field, (string) $newEpoch, $catalogHash ?? ''],
        );

        return (int) $result;
    }

    /**
     * Seeds or advances all 4 epochs and catalog hash monotonically in `{authz:<accountId>}:epochs`.
     */
    public function seedEpochsMonotonic(string $accountId, string $actorId, EpochVector $epochs): void
    {
        $this->bumpEpochMonotonic($accountId, 'pol', $epochs->policyEpoch, $epochs->catalogHash);
        $this->bumpEpochMonotonic($accountId, 'rev:'.$actorId, $epochs->revEpoch);
        $this->bumpEpochMonotonic($accountId, 'rol:'.$actorId, $epochs->roleEpoch);
        $this->bumpEpochMonotonic($accountId, 'seat:'.$actorId, $epochs->appSeatEpoch);
    }

    /**
     * Cross-cell fail-closed resolution (`S11`, Anti-Blocker #3):
     * 1. Attempts 1-RTT Redis `EVALSHA_RO` + Ed25519 verification.
     * 2. On `CACHE_MISS` or Redis error, NEVER degrades to allow: dispatches signed Wire RPC
     *    `POST /internal/v1/crm/access/evaluate-batch` with `FlexCrm-*` headers.
     * 3. If Wire fails or is unavailable -> throws `503 access.authority_unavailable`.
     *
     * @param list<array<string, mixed>> $batchChecks
     * @return array{source: 'redis_cache'|'wire_fallback', token?: AuthzContextToken, epochs?: EpochVector, batch_response?: array<string, mixed>}
     */
    public function resolveOrEvaluateBatchFallback(
        string $accountId,
        string $companyId,
        string $actorId,
        string $activeRoleId,
        string $ed25519PublicKey,
        array $batchChecks,
        ?WireDeadlineBudget $deadline = null,
        ?int $nowTimestamp = null,
        ?WireContext $wireContext = null,
    ): array {
        try {
            $cached = $this->readAuthzContext(
                $accountId,
                $companyId,
                $actorId,
                $activeRoleId,
                $ed25519PublicKey,
                $nowTimestamp,
            );
            if ($cached !== null) {
                return [
                    'source' => 'redis_cache',
                    'epochs' => $cached['epochs'],
                    'token' => $cached['token'],
                ];
            }
        } catch (DomainProblem $problem) {
            // Cryptographic tamper or binding mismatch MUST fail closed immediately, never silently fallback to allow.
            if (in_array($problem->errorCode, ['access.context_token_invalid', 'access.context_token_binding_mismatch'], true)) {
                throw $problem;
            }
        } catch (Throwable) {
            // Redis unavailable -> fall through to signed Wire RPC fallback (never degrade-to-allow).
        }

        // S04: verify outside DB transaction BEFORE either fallback path executes.
        try {
            if ($this->transactionGuard !== null) {
                ($this->transactionGuard)();
            }
            $this->wireClient?->refuseInsideTransaction();
        } catch (Throwable $error) {
            throw self::authorityUnavailable($error);
        }

        $budget = $deadline ?? WireDeadlineBudget::start(250);
        if ($budget->remainingMs() < WireDeadlineBudget::CALLER_MIN_MS) {
            throw self::authorityUnavailable();
        }
        $payload = [
            'account_id' => $accountId,
            'company_id' => $companyId,
            'actor_id' => $actorId,
            'active_role_id' => $activeRoleId,
            'checks' => $batchChecks,
        ];

        if ($this->wireEvaluateBatchFallback !== null) {
            try {
                $response = ($this->wireEvaluateBatchFallback)($payload, $budget);

                return [
                    'source' => 'wire_fallback',
                    'batch_response' => $response,
                ];
            } catch (DomainProblem $problem) {
                throw $problem;
            } catch (Throwable $error) {
                throw self::authorityUnavailable($error);
            }
        }

        if ($this->wireClient !== null) {
            $context = $wireContext ?? ($this->wireContextResolver !== null
                ? ($this->wireContextResolver)($accountId, $companyId, $actorId, $activeRoleId)
                : null);

            if (!$context instanceof WireContext) {
                throw self::authorityUnavailable();
            }

            try {
                $canonicalJson = ($this->canonicalizer ?? new JcsCanonicalizer())->canonicalizeValue($payload, zeroFloat: true);
                $receipt = $this->wireClient->call(
                    operation: self::evaluateBatchWireOperation(),
                    context: $context,
                    operationId: UuidV7::generate(),
                    idempotencyKey: null,
                    json: $canonicalJson,
                    budget: $budget,
                );

                $result = $receipt->result;
                if ($result->outcome !== WireOutcome::Applied || $result->status < 200 || $result->status >= 300) {
                    throw self::authorityUnavailable();
                }

                $decoded = [];
                if ($result->data !== null) {
                    $raw = json_decode(json_encode($result->data, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
                    if (!is_array($raw)) {
                        throw self::authorityUnavailable();
                    }
                    /** @var array<string, mixed> $decoded */
                    $decoded = $raw;
                }

                return [
                    'source' => 'wire_fallback',
                    'batch_response' => $decoded,
                ];
            } catch (DomainProblem $problem) {
                throw $problem;
            } catch (Throwable $error) {
                throw self::authorityUnavailable($error);
            }
        }

        throw self::authorityUnavailable();
    }

    /**
     * Canonical Wire operation descriptor for cross-cell fail-closed batch fallback.
     */
    public static function evaluateBatchWireOperation(): WireOperation
    {
        return new WireOperation(
            name: self::WIRE_EVALUATE_BATCH_OPERATION,
            method: 'POST',
            path: self::WIRE_EVALUATE_BATCH_PATH,
            mutation: false,
        );
    }

    /**
     * @param list<string> $keys
     * @param list<string> $args
     */
    private function evalShaReadOnly(string $sha1, string $script, array $keys, array $args): mixed
    {
        $payload = [$sha1, count($keys), ...$keys, ...$args];

        try {
            return $this->redis->command('EVALSHA_RO', $payload);
        } catch (Throwable $error) {
            if (!$this->isNoScriptError($error)) {
                // Fallback for Redis servers or wrappers lacking EVALSHA_RO while preserving read-only script semantics.
                if (stripos($error->getMessage(), 'unknown command') !== false) {
                    return $this->redis->eval($script, count($keys), ...$keys, ...$args);
                }
                throw $error;
            }

            $loadedSha = (string) $this->redis->command('SCRIPT', ['LOAD', $script]);

            return $this->redis->command('EVALSHA_RO', [$loadedSha, count($keys), ...$keys, ...$args]);
        }
    }

    /**
     * @param list<string> $keys
     * @param list<string> $args
     */
    private function evalShaWrite(string $sha1, string $script, array $keys, array $args): mixed
    {
        $payload = [$sha1, count($keys), ...$keys, ...$args];

        try {
            return $this->redis->command('EVALSHA', $payload);
        } catch (Throwable $error) {
            if (!$this->isNoScriptError($error)) {
                throw $error;
            }

            $loadedSha = (string) $this->redis->command('SCRIPT', ['LOAD', $script]);

            return $this->redis->command('EVALSHA', [$loadedSha, count($keys), ...$keys, ...$args]);
        }
    }

    private function isNoScriptError(Throwable $error): bool
    {
        return stripos($error->getMessage(), 'NOSCRIPT') !== false;
    }

    private static function authorityUnavailable(?Throwable $previous = null): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Unavailable,
            errorCode: 'access.authority_unavailable',
            detail: 'Access authority cache missed and signed Wire fallback POST /internal/v1/crm/access/evaluate-batch failed.',
            retryable: true,
            previous: $previous,
        );
    }
}
