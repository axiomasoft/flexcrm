<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tenancy;

use Closure;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use Illuminate\Database\Connectors\PostgresConnector;
use InvalidArgumentException;
use PDO;
use Pdo\Pgsql;
use Tenant\Contracts\Context\FacetAccess;
use Tenant\Contracts\Verification\FacetAccessFactory;
use Tenant\Contracts\Verification\RuntimeConnectionVerifier;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Throwable;

final readonly class TenantBindingAdapter implements RuntimeConnectionVerifier, FacetAccessFactory
{
    private const string DOMAIN = "tenant-route-descriptor/v1\0";

    /**
     * @param array<string, string> $trustedKeys Ed25519 public keys, indexed by key ID
     * @param (Closure(array<string, mixed>): PDO)|null $connect
     */
    public function __construct(private array $trustedKeys, private ?Closure $connect = null) {}

    public function fromRoute(array $route, array $options = []): FacetAccess
    {
        return new PostgresBindingAccess($route, $options);
    }

    public function verify(BindingVerificationInput $input): VerifiedBinding
    {
        $access = $this->validatedAccess($input);
        try {
            $pdo = $this->connect === null
                ? new PostgresConnector()->connect($access->route)
                : ($this->connect)($access->route);
        } catch (Throwable) {
            throw new BindingMismatch();
        }

        return $this->verifyMarker($input, $access, $pdo);
    }

    public function verifyConnection(BindingVerificationInput $input, object $connection): VerifiedBinding
    {
        if (!$connection instanceof PDO) {
            throw new BindingMismatch();
        }

        return $this->verifyMarker($input, $this->validatedAccess($input), $connection);
    }

    private function validatedAccess(BindingVerificationInput $input): PostgresBindingAccess
    {
        $access = $input->access;
        if (!$access instanceof PostgresBindingAccess) {
            throw new BindingMismatch();
        }
        $signed = $access->options['signed_route'] ?? null;
        if (!is_array($signed)) {
            throw new BindingMismatch();
        }
        $required = ['resource_ref', 'incarnation', 'route_revision', 'recovery_generation', 'cluster_id', 'host',
            'port', 'database', 'key_id', 'signature'];
        if (array_diff($required, array_keys($signed)) !== []
            || array_diff(array_keys($signed), [...$required, 'expires_at']) !== []) {
            throw new BindingMismatch();
        }
        foreach (array_diff($required, ['port']) as $field) {
            if (!is_string($signed[$field]) || $signed[$field] === '' || strlen($signed[$field]) > 256
                || preg_match('/[\x00-\x1f\x7f]/', $signed[$field]) === 1) {
                throw new BindingMismatch();
            }
        }
        $expiry = $signed['expires_at'] ?? null;
        if (!is_int($signed['port']) || $signed['port'] < 1 || $signed['port'] > 65535
            || (array_key_exists('expires_at', $signed) && (!is_int($expiry) || $expiry <= time()))) {
            throw new BindingMismatch();
        }
        $this->assertSignature($signed);
        if ($signed['resource_ref'] !== $input->expected->resourceRef
            || $signed['incarnation'] !== $input->expected->incarnation
            || !TenantRefBridge::isUuidV7($signed['incarnation'])) {
            throw new StaleIncarnation();
        }
        if ($signed['route_revision'] !== $input->expected->routeRevision) {
            throw new StaleRoute();
        }
        RecoveryGenerationFence::assertMatches($access->options['recovery_generation'] ?? null, $signed['recovery_generation']);

        $route = $access->route;
        $port = $route['port'] ?? 5432;
        $pdoOptions = $route['options'] ?? [];
        $requiredOptions = [Pgsql::ATTR_DISABLE_PREPARES => true, PDO::ATTR_PERSISTENT => false, PDO::ATTR_EMULATE_PREPARES => false];
        $routeKeys = ['driver', 'host', 'port', 'database', 'username', 'password', 'sslmode',
            'sslcert', 'sslkey', 'sslrootcert', 'options'];
        if (array_diff(array_keys($route), $routeKeys) !== [] || array_key_exists('options', $access->options)
            || ($route['driver'] ?? null) !== 'pgsql'
            || preg_match('/\A[A-Za-z0-9._:\/\[\]-]+\z/', $signed['host']) !== 1
            || preg_match('/\A[A-Za-z0-9_.-]+\z/', $signed['database']) !== 1
            || $signed['host'] !== ($route['host'] ?? null) || $signed['database'] !== ($route['database'] ?? null)
            || (string) $signed['port'] !== (is_int($port) || is_string($port) ? (string) $port : null)
            || !is_string($route['username'] ?? null) || !is_string($route['password'] ?? null)
            || $route['username'] === '' || $route['password'] === ''
            || !is_array($pdoOptions) || array_diff_key($pdoOptions, $requiredOptions) !== []) {
            throw new BindingMismatch();
        }
        foreach ($requiredOptions as $key => $value) {
            if (($pdoOptions[$key] ?? null) !== $value) {
                throw new BindingMismatch();
            }
        }
        return $access;
    }

    /** @param array<string, mixed> $signed */
    private function assertSignature(array $signed): void
    {
        $key = self::decode($this->trustedKeys[$signed['key_id']] ?? '');
        $signature = self::decode($signed['signature']);
        unset($signed['signature']);

        try {
            $json = new JcsCanonicalizer()->canonicalize(json_encode($signed, JSON_THROW_ON_ERROR), zeroFloat: true);
        } catch (Throwable) {
            throw new BindingMismatch();
        }
        if (strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($signature, self::DOMAIN.$json, $key)) {
            throw new BindingMismatch();
        }
    }

    private static function decode(mixed $encoded): string
    {
        if (!is_string($encoded) || preg_match('/\A[A-Za-z0-9_-]+\z/', $encoded) !== 1) {
            return '';
        }

        return base64_decode(strtr($encoded, '-_', '+/'), true) ?: '';
    }

    private function verifyMarker(BindingVerificationInput $input, PostgresBindingAccess $access, PDO $pdo): VerifiedBinding
    {
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $pdo->getAttribute(PDO::ATTR_PERSISTENT) !== false
                || $pdo->inTransaction()) {
                throw new InvalidArgumentException();
            }
            PostgresIdentity::verify($pdo, $access->route['database'], $access->route['username'], restricted: true);
            $statement = $pdo->prepare(<<<'SQL'
                SELECT recovery_generation
                  FROM public.tenant_binding
                 WHERE singleton AND protocol = 'tenant.binding/1' AND owner_id = 'tenant-postgres'
                   AND resource_ref = ? AND incarnation = ?
                   AND pg_catalog.current_database() = ? AND session_user = ? AND current_user = session_user
                SQL);
            if ($statement === false || !$statement->execute([
                $input->expected->resourceRef, $input->expected->incarnation, $access->route['database'], $access->route['username'],
            ])
                || !is_array($row = $statement->fetch(PDO::FETCH_ASSOC)) || $statement->fetch(PDO::FETCH_ASSOC) !== false) {
                throw new InvalidArgumentException();
            }
        } catch (Throwable) {
            throw new BindingMismatch();
        }

        $generation = $access->options['recovery_generation'];
        RecoveryGenerationFence::assertMatches($generation, $row['recovery_generation'] ?? null);

        return new VerifiedBinding($input->expected, 'tenant-postgres', $generation);
    }
}


/** @internal Process-local output of the upstream FacetAccessFactory seam. */
final readonly class PostgresBindingAccess implements FacetAccess
{
    /**
     * @param array<string, mixed> $route
     * @param array<string, mixed> $options
     */
    public function __construct(public array $route, public array $options) {}

    public function __serialize(): array
    {
        throw new \LogicException('PostgreSQL binding access is process local.');
    }

    public function __unserialize(array $data): void
    {
        throw new \LogicException('PostgreSQL binding access is process local.');
    }
}
