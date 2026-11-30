<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use PDO;
use Pdo\Pgsql;
use RuntimeException;

/**
 * Shared direct PostgreSQL connection helper for provisioning console commands,
 * enforcing verify-full TLS by default and refusing disable/prefer outside testing.
 */
final class ConsoleDirectPdoHelper
{
    /** @var list<string> */
    private const array ALL_SSLMODES = ['disable', 'prefer', 'require', 'verify-ca', 'verify-full'];

    /** @var list<string> */
    private const array STRICT_SSLMODES = ['require', 'verify-ca', 'verify-full'];

    public static function resolveSslMode(?string $explicit = null): string
    {
        $mode = $explicit;
        if ($mode === null || $mode === '') {
            $env = getenv('DB_SSLMODE');
            $mode = is_string($env) && $env !== '' ? $env : 'verify-full';
        }
        $allowed = DirectClusterConnectionFactory::isTestingEnvironment()
            ? self::ALL_SSLMODES
            : self::STRICT_SSLMODES;
        if (!in_array($mode, $allowed, true)) {
            throw new RuntimeException("Invalid or insecure DB_SSLMODE '{$mode}' for current environment.");
        }

        return $mode;
    }

    public static function connect(
        string $host,
        string $port,
        string $database,
        string $user,
        #[\SensitiveParameter] string $password,
        string $sslmode,
        int $seconds = 5,
    ): PDO {
        $verifiedMode = self::resolveSslMode($sslmode);

        return new PDO(
            "pgsql:host={$host};port={$port};dbname={$database};sslmode={$verifiedMode};connect_timeout={$seconds}",
            $user,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => false,
                Pgsql::ATTR_DISABLE_PREPARES => true,
            ],
        );
    }

    public static function requireEnv(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value) || trim($value) === '') {
            throw new RuntimeException("Required explicit database environment variable missing: {$name}");
        }

        return $value;
    }
}
