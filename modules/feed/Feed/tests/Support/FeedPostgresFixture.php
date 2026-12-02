<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Integration;

use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use PDO;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final class FeedPostgresFixture
{
    public static function id(): string
    {
        return Uuid::uuid7()->toString();
    }

    public static function connect(Connection $fixture, string $role, bool $admin = false): PostgresConnection
    {
        $password = getenv($admin ? 'TEST_PGPASSWORD' : 'FLEXCRM_DB_PASSWORD_'.strtoupper($role));
        if ($password === false) {
            throw new RuntimeException('Missing PostgreSQL fixture credentials.');
        }
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $fixture->getConfig('host'),
            $fixture->getConfig('port'), $fixture->getDatabaseName());
        $pdo = new PDO($dsn, $role, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        PostgresIdentity::verify($pdo, $fixture->getDatabaseName(), $role, restricted: !$admin);

        return new PostgresConnection($pdo, $fixture->getDatabaseName(), '',
            array_replace($fixture->getConfig(), ['username' => $role]));
    }

    /** @param list<string> $capabilities */
    public static function access(
        Connection $db,
        array $capabilities,
        ?string $company = null,
        ?string $actor = null,
        ?string $roleSlug = null,
        ?string $account = null,
    ): FeedAccess {
        $binding = $db->selectOne('SELECT * FROM public.tenant_binding WHERE singleton');
        if ((int) $db->scalar('SHOW server_version_num') < 190000 || $binding === null) {
            throw new RuntimeException('An owned bound PostgreSQL 19 fixture is required.');
        }

        $company ??= self::id();
        $resourceAccount = substr($binding->resource_ref, -36);

        return new FeedAccess(new ScopeContext('flexcrm', $account ?? (Uuid::isValid($resourceAccount) ? $resourceAccount : self::id()),
            $binding->incarnation, $company, ScopeMode::Scoped, [$company], $actor ?? self::id(), self::id(),
            SchemaSearchPath::from(['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']),
            activeRoleSlug: $roleSlug, scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                $binding->resource_ref, $binding->incarnation, $binding->recovery_generation, $binding->protocol, $binding->owner_id,
            ), statementTimeoutMs: 10000), $capabilities);
    }
}
