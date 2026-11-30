<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class PostgresRoleProvisioner
{
    /**
     * @param  array<string, string>  $loginPasswords
     * @return array{roles_provisioned: int, cell_roles: int, utility_roles: int, password_encryption: string}
     */
    public function provision(PDO $dbaPdo, #[\SensitiveParameter] array $loginPasswords): array
    {
        self::assertDbaSession($dbaPdo);
        $encryption = (string) $dbaPdo->query('SHOW password_encryption')->fetchColumn();
        if ($encryption !== 'scram-sha-256') {
            throw new RuntimeException('PostgreSQL password_encryption must be scram-sha-256; found '.$encryption.'.');
        }

        $definitions = ClusterRoleCatalog::roleDefinitions();
        foreach ($definitions as $name => $spec) {
            if ($spec['login']) {
                $password = $loginPasswords[$name] ?? null;
                if (!is_string($password) || $password === '' || str_contains($password, "\0")) {
                    throw new InvalidArgumentException("Explicit non-empty SCRAM password required for LOGIN role {$name}.");
                }
            }
        }

        $startedTx = !$dbaPdo->inTransaction();
        if ($startedTx) {
            $dbaPdo->beginTransaction();
        }
        try {
            $dbaPdo->exec("SET LOCAL lock_timeout = '5s'; SET LOCAL statement_timeout = '30s'");

            foreach ($definitions as $name => $spec) {
                $quotedRole = ClusterRoleCatalog::quoteIdent($name);
                $attributes = [
                    $spec['login'] ? 'LOGIN' : 'NOLOGIN',
                    'NOSUPERUSER',
                    'NOCREATEDB',
                    'NOCREATEROLE',
                    $spec['inherit'] ? 'INHERIT' : 'NOINHERIT',
                    $spec['replication'] ? 'REPLICATION' : 'NOREPLICATION',
                    $spec['bypassrls'] ? 'BYPASSRLS' : 'NOBYPASSRLS',
                ];
                if ($spec['login']) {
                    $quotedPassword = $dbaPdo->quote($loginPasswords[$name]);
                    if ($quotedPassword === false) {
                        throw new RuntimeException("Failed to quote password for role {$name}.");
                    }
                    $attributes[] = 'PASSWORD '.$quotedPassword;
                }
                $attrSql = implode(' ', $attributes);
                $literalRole = $dbaPdo->quote($name);

                $dbaPdo->exec(sprintf(
                    'DO $role$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = %s) THEN CREATE ROLE %s; END IF; END $role$;',
                    $literalRole,
                    $quotedRole,
                ));
                $dbaPdo->exec("ALTER ROLE {$quotedRole} WITH {$attrSql}");

                foreach ($spec['timeouts'] as $setting => $value) {
                    $dbaPdo->exec(sprintf(
                        'ALTER ROLE %s SET %s = %s',
                        $quotedRole,
                        ClusterRoleCatalog::quoteIdent($setting),
                        $dbaPdo->quote($value),
                    ));
                }
            }

            $this->reconcileMemberships($dbaPdo, $definitions);

            $extraBypass = $dbaPdo->query(<<<'SQL'
                SELECT rolname FROM pg_catalog.pg_roles
                 WHERE rolbypassrls AND NOT rolsuper
                   AND rolname NOT IN ('org_tree_reader', 'flexcrm_archiver', 'flexcrm_replicator')
                SQL)->fetchAll(PDO::FETCH_COLUMN);
            if ($extraBypass !== []) {
                throw new RuntimeException('Unexpected BYPASSRLS roles present: '.implode(', ', $extraBypass));
            }

            if ($startedTx) {
                $dbaPdo->commit();
            }
        } catch (Throwable $failure) {
            if ($startedTx && $dbaPdo->inTransaction()) {
                $dbaPdo->rollBack();
            }
            throw $failure;
        }

        return [
            'roles_provisioned' => count($definitions),
            'cell_roles' => count(ClusterRoleCatalog::CELL_PREFIXES) * 5,
            'utility_roles' => count(ClusterRoleCatalog::UTILITY_ROLES),
            'password_encryption' => $encryption,
        ];
    }

    public static function assertDbaSession(PDO $pdo): void
    {
        $row = $pdo->query(<<<'SQL'
            SELECT current_setting('server_version_num')::integer AS server_version_num,
                   pg_catalog.current_database() AS database_name,
                   session_user AS session_user,
                   current_user AS current_user,
                   r.rolsuper,
                   r.rolcreaterole
              FROM pg_catalog.pg_roles r
             WHERE r.rolname = current_user
            SQL)->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw new RuntimeException('Cannot verify DBA session role.');
        }
        $major = intdiv((int) $row['server_version_num'], 10000);
        if ($major !== 19) {
            throw new RuntimeException("PostgreSQL 19 is required; detected version {$major}.");
        }
        $currentUser = (string) $row['current_user'];
        if (isset(ClusterRoleCatalog::roleDefinitions()[$currentUser])) {
            throw new RuntimeException("Cluster role {$currentUser} cannot execute privileged DBA bootstrap operations.");
        }
        if (!ClusterRoleCatalog::asBool($row['rolsuper'] ?? null)) {
            throw new RuntimeException('Privileged DBA bootstrap requires a PostgreSQL superuser DBA role.');
        }
    }

    /** @param array<string, array<string, mixed>> $definitions */
    private function reconcileMemberships(PDO $dbaPdo, array $definitions): void
    {
        $memberships = $dbaPdo->query(<<<'SQL'
            SELECT member.rolname AS member, parent.rolname AS parent, grantor.rolname AS grantor,
                   m.admin_option, m.inherit_option, m.set_option
              FROM pg_catalog.pg_auth_members m
              JOIN pg_catalog.pg_roles member ON member.oid = m.member
              JOIN pg_catalog.pg_roles parent ON parent.oid = m.roleid
              JOIN pg_catalog.pg_roles grantor ON grantor.oid = m.grantor
            SQL)->fetchAll(PDO::FETCH_ASSOC);
        $grantor = $dbaPdo->query('SELECT current_user')->fetchColumn();
        foreach ($memberships as $membership) {
            $name = $membership['member'];
            if (!isset($definitions[$name])) {
                continue;
            }
            if ($definitions[$name]['member_of'] === $membership['parent']
                && !ClusterRoleCatalog::asBool($membership['admin_option'])
                && ClusterRoleCatalog::asBool($membership['inherit_option'])
                && ClusterRoleCatalog::asBool($membership['set_option'])
                && $membership['grantor'] === $grantor) {
                continue;
            }
            $dbaPdo->exec(sprintf(
                'REVOKE %s FROM %s GRANTED BY %s CASCADE',
                ClusterRoleCatalog::catalogIdentifier($membership['parent']),
                ClusterRoleCatalog::quoteIdent($name),
                ClusterRoleCatalog::catalogIdentifier($membership['grantor']),
            ));
        }
        foreach ($definitions as $name => $spec) {
            if ($spec['member_of'] !== null) {
                $owner = ClusterRoleCatalog::quoteIdent($spec['member_of']);
                $member = ClusterRoleCatalog::quoteIdent($name);
                $dbaPdo->exec("GRANT {$owner} TO {$member} WITH ADMIN FALSE, INHERIT TRUE, SET TRUE");
            }
        }
    }
}
