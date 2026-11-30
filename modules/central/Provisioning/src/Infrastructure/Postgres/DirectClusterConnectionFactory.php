<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use PDO;
use Pdo\Pgsql;
use RuntimeException;

final readonly class DirectClusterConnectionFactory
{
    public function __construct(private Repository $config) {}

    public function management(string $cluster): PDO
    {
        return $this->connect($cluster, $this->setting($cluster, 'management.database'), 'management');
    }

    public function connect(string $cluster, string $database, string $profile): PDO
    {
        $host = $this->setting($cluster, 'direct_host');
        $username = $this->setting($cluster, $profile.'.username');
        $sslmode = $this->config->get('provisioning.clusters.'.$cluster.'.sslmode', 'verify-full');
        if (!preg_match('/\A[a-zA-Z0-9_.:-]+\z/', $host) || !preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $database)
            || !preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $username)
            || (!in_array($sslmode, ['verify-full', 'verify-ca'], true)
                && !($sslmode === 'disable' && self::isTestingEnvironment()))) {
            throw new RuntimeException('Invalid direct PostgreSQL route.');
        }
        $password = $this->config->get('provisioning.clusters.'.$cluster.'.'.$profile.'.password');
        if (!is_string($password)) {
            throw new RuntimeException('Explicit PostgreSQL credentials are required.');
        }
        $pdo = new PDO(
            "pgsql:host={$host};port=5432;dbname={$database};sslmode={$sslmode};connect_timeout=5",
            $username,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_EMULATE_PREPARES => false, Pgsql::ATTR_DISABLE_PREPARES => true,
            ],
        );
        $pdo->exec("SET search_path = pg_catalog, pg_temp; SET statement_timeout = '45s'; SET lock_timeout = '2s'; "
            ."SET idle_in_transaction_session_timeout = '45s'; SET transaction_timeout = '55s'; SET idle_session_timeout = '70s'");
        $identity = $pdo->query(<<<'SQL'
            SELECT pg_catalog.current_database() AS db, current_user AS role,
                pg_catalog.current_setting('server_version_num')::integer / 10000 AS major
            SQL)->fetch(PDO::FETCH_ASSOC);
        if ($identity['db'] !== $database || $identity['role'] !== $username || (int) $identity['major'] !== 19) {
            throw new RuntimeException('Direct PostgreSQL database, version or role mismatch.');
        }

        return $pdo;
    }

    public function routeRef(string $cluster, string $kind): string
    {
        return $this->setting($cluster, $kind.'_dsn_ref');
    }

    public function setting(string $cluster, string $key): string
    {
        $value = $this->config->get('provisioning.clusters.'.$cluster.'.'.$key);
        if (!is_string($value) || $value === '') {
            throw new RuntimeException('Provisioning cluster configuration is missing.');
        }

        return $value;
    }

    public static function isTestingEnvironment(): bool
    {
        if (getenv('APP_ENV') !== 'testing'
            || (array_key_exists('APP_ENV', $_ENV) && $_ENV['APP_ENV'] !== 'testing')) {
            return false;
        }
        if (class_exists(Container::class)) {
            $container = Container::getInstance();
            if ($container->bound('env') && $container->make('env') !== 'testing') {
                return false;
            }
        }

        return true;
    }
}
