<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Presentation\Console;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\PostgresClusterProbe;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\SchemaDigestCalculator;
use FlexCrm\Modules\Provisioning\Infrastructure\PostCloneVerifier;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantEntitlementSnapshotSigner;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantInitialSeeder;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantRoutePublisher;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use PDO;
use Pdo\Pgsql;
use RuntimeException;
use Throwable;

/**
 * Universal, idempotent tenant account & admin role provisioning command (`cp:tenant:provision`).
 * Invokable both by billing provisioning workflows with real customer details and by local/staging
 * bootstraps via explicit arguments or `FLEXCRM_SEED_*` environment variables.
 */
final class ProvisionTenantCommand extends Command
{
    private const string CONNECT_ROLES = 'crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator, '
        .'office_files_runtime, office_files_worker, office_files_maintenance, office_files_migrator, '
        .'messenger_runtime, messenger_worker, messenger_maintenance, messenger_migrator, '
        .'feed_runtime, feed_worker, feed_maintenance, feed_migrator, '
        .'ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance, ai_gateway_migrator, '
        .'flexcrm_archiver, flexcrm_replicator';

    protected $signature = 'cp:tenant:provision
        {--email= : Owner email (or env FLEXCRM_SEED_ADMIN_EMAIL)}
        {--password= : Owner plaintext password hashed as Argon2id (or env FLEXCRM_SEED_ADMIN_PASSWORD)}
        {--password-hash= : Pre-hashed Argon2id password}
        {--full-name= : Owner full name (or env FLEXCRM_SEED_ADMIN_NAME)}
        {--slug= : Account subdomain slug (or env FLEXCRM_SEED_ACCOUNT_SLUG)}
        {--account-name= : Account display name (or env FLEXCRM_SEED_ACCOUNT_NAME)}
        {--company-name= : Primary legal entity name (or env FLEXCRM_SEED_COMPANY_NAME)}
        {--domain= : Explicit domain hostname (defaults to <slug>.<base-domain>)}
        {--base-domain= : Base domain (or env FLEXCRM_BASE_DOMAIN, default flexcrm.ru)}
        {--plan-version=plan_standard_v1 : Base plan version identifier}
        {--org-mode=single : Organization mode (single|holding)}
        {--locale=ru-RU : Owner default locale}
        {--timezone=Europe/Moscow : Owner timezone}
        {--cluster-id= : Target cluster UUIDv7 (or generated deterministically from dev cluster)}
        {--pg-host= : PostgreSQL host for signed route (default DB_HOST)}
        {--pg-port= : PostgreSQL port for signed route (default DB_PORT)}
        {--template-version=1 : Golden template version}
        {--extra-roles= : Comma-separated extra system role codes for owner (e.g. employee)}
        {--republish-routes-only : Only republish Redis signed routes and refresh entitlement snapshots}
        {--json : Output JSON receipt}';

    protected $description = 'Universally provision a tenant account, clone golden template, seed owner/admin roles, and publish signed route';

    public function handle(CacheFactory $cache): int
    {
        $host = $this->envOr('DB_HOST', '127.0.0.1');
        $port = $this->envOr('DB_PORT', '5432');
        $controlDb = $this->envOr('DB_DATABASE', 'flexcrm_control');
        $sslmode = $this->resolveCliSslMode();

        $dbaUser = $this->envOr('DB_ADMIN_USER', $this->envOr('DB_USERNAME', 'postgres'));
        $dbaPass = getenv('DB_ADMIN_PASSWORD');
        if (!is_string($dbaPass) || $dbaPass === '') {
            $dbaPass = (string) (getenv('DB_PASSWORD') ?: '');
        }
        $maintPass = (string) (getenv('FLEXCRM_DB_PASSWORD_CRM_CORE_MAINTENANCE') ?: $dbaPass);
        $runtimePass = (string) (getenv('FLEXCRM_DB_PASSWORD_CRM_CORE_RUNTIME') ?: $dbaPass);

        $routeHost = (string) ($this->option('pg-host') ?: $host);
        $routePort = (int) ($this->option('pg-port') ?: $port);

        $controlPdo = $this->connectPg($host, $port, $controlDb, $dbaUser, $dbaPass, $sslmode);
        $recoveryGen = $this->ensureControlAnchor($controlPdo);
        $templateVersion = (int) ($this->option('template-version') ?: 1);
        $clusterId = $this->ensureCluster($controlPdo, (string) ($this->option('cluster-id') ?: ''), $templateVersion);

        $publisher = new TenantRoutePublisher($cache);
        $signer = new TenantEntitlementSnapshotSigner();

        if ((bool) $this->option('republish-routes-only')) {
            $count = $this->republishAllActive($controlPdo, $publisher, $signer, $host, $port, $sslmode, $maintPass, $routeHost, $routePort);
            $result = ['status' => 'republished', 'accounts' => $count];
            $this->emitOutput($result);

            return self::SUCCESS;
        }

        $email = $this->resolveValue('email', 'FLEXCRM_SEED_ADMIN_EMAIL');
        $password = $this->resolveValue('password', 'FLEXCRM_SEED_ADMIN_PASSWORD');
        $passwordHash = $this->option('password-hash');
        $fullName = $this->resolveValue('full-name', 'FLEXCRM_SEED_ADMIN_NAME') ?: 'Администратор FlexCRM';
        $slug = strtolower(trim($this->resolveValue('slug', 'FLEXCRM_SEED_ACCOUNT_SLUG') ?: 'buro-sever'));
        $accountName = $this->resolveValue('account-name', 'FLEXCRM_SEED_ACCOUNT_NAME') ?: 'Бюро Север';
        $companyName = $this->resolveValue('company-name', 'FLEXCRM_SEED_COMPANY_NAME') ?: 'ООО «Бюро Север»';
        $baseDomain = strtolower(trim($this->resolveValue('base-domain', 'FLEXCRM_BASE_DOMAIN') ?: 'flexcrm.ru'));
        $domain = strtolower(trim((string) ($this->option('domain') ?: "{$slug}.{$baseDomain}")));
        $orgMode = (string) ($this->option('org-mode') ?: 'single');
        $planVersion = (string) ($this->option('plan-version') ?: 'plan_standard_v1');
        $locale = (string) ($this->option('locale') ?: 'ru-RU');
        $timezone = (string) ($this->option('timezone') ?: 'Europe/Moscow');
        $extraRoles = array_values(array_filter(array_map('trim', explode(',', (string) ($this->option('extra-roles') ?: '')))));

        if ($email === '' || ($password === '' && (!is_string($passwordHash) || $passwordHash === ''))) {
            $this->error('Email and password (or --password-hash / FLEXCRM_SEED_ADMIN_EMAIL + FLEXCRM_SEED_ADMIN_PASSWORD) are required.');

            return self::FAILURE;
        }
        if (preg_match('/\A[a-z0-9][a-z0-9-]{1,61}[a-z0-9]\z/', $slug) !== 1) {
            $this->error("Invalid account slug '{$slug}'.");

            return self::FAILURE;
        }

        $hash = is_string($passwordHash) && $passwordHash !== ''
            ? $passwordHash
            : password_hash($password, PASSWORD_ARGON2ID);

        $existing = $this->findExistingAccountBySlug($controlPdo, $slug);
        if ($existing !== null) {
            $this->syncExistingIdentityPassword($controlPdo, $existing['owner_identity_id'], $email, $fullName, $hash);
            $this->ensureDomain($controlPdo, $existing['account_id'], $domain, $baseDomain);
            $snapshot = $signer->sign($existing['account_id'], (int) $existing['policy_epoch'], $existing['org_mode'], $existing['base_plan_version']);
            $this->refreshTenantEntitlementRow($host, $port, $existing['database_name'], $sslmode, $maintPass, $existing['account_id'], $existing['org_mode'], $existing['base_plan_version'], $snapshot);
            $publisher->publish([
                'account_id' => $existing['account_id'],
                'cluster_id' => $existing['cluster_id'],
                'database_name' => $existing['database_name'],
                'incarnation' => $existing['incarnation'],
                'route_revision' => $existing['route_revision'],
                'recovery_generation' => $existing['recovery_generation'],
                'host' => $routeHost,
                'port' => $routePort,
                'slug' => $slug,
                'display_name' => $accountName,
                'subdomain_host' => $domain,
            ]);

            $this->emitOutput([
                'status' => 'already_provisioned',
                'account_id' => $existing['account_id'],
                'slug' => $slug,
                'domain' => $domain,
                'database' => $existing['database_name'],
                'owner_identity_id' => $existing['owner_identity_id'],
                'email' => $email,
            ]);

            return self::SUCCESS;
        }

        $template = $this->loadSealedTemplate($controlPdo, $templateVersion);
        $identityId = $this->ensureIdentity($controlPdo, $email, $fullName, $hash, $locale, $timezone);
        $accountId = UuidV7::generate();
        $incarnation = UuidV7::generate();
        $databaseName = 'acc_'.str_replace('-', '', $accountId);
        $resourceRef = 'account:'.$accountId;
        $poolerRef = "pgbouncer://{$routeHost}:{$routePort}/{$databaseName}";
        $directRef = "postgres://{$routeHost}:{$routePort}/{$databaseName}";

        $provisionCmd = $this->buildCommand($identityId, $email, $fullName, $locale, $timezone, $slug, $accountName, $orgMode, $companyName, $planVersion);
        $signedSnapshot = $signer->sign($accountId, 1, $orgMode, $planVersion);

        $controlPdo->beginTransaction();
        try {
            $controlPdo->prepare(<<<'SQL'
                INSERT INTO provisioning.cp_accounts (
                    id, slug, signup_key, tenant_resource_ref, owner_identity_id, org_mode, base_plan_version, policy_epoch, is_sim_resource, status
                ) VALUES (?, ?, ?, ?, ?, ?, ?, 1, false, 'provisioning')
                SQL)->execute([$accountId, $slug, 'cli:'.$slug.':'.$accountId, $resourceRef, $identityId, $orgMode, $planVersion]);

            $this->ensureDomain($controlPdo, $accountId, $domain, $baseDomain);

            $controlPdo->prepare(<<<'SQL'
                INSERT INTO provisioning.tenant_pg_resources (
                    id, cluster_id, template_version, status, resource_ref, incarnation, database_name, route_revision, recovery_generation, capacity_released
                ) VALUES (?, ?, ?, 'provisioning', ?, ?, ?, '1', ?, false)
                SQL)->execute([UuidV7::generate(), $clusterId, $templateVersion, $resourceRef, $incarnation, $databaseName, $recoveryGen]);

            $controlPdo->commit();
        } catch (Throwable $failure) {
            if ($controlPdo->inTransaction()) {
                $controlPdo->rollBack();
            }
            throw $failure;
        }

        $this->cloneAndStampTenantDb($controlPdo, $host, $port, $sslmode, $dbaUser, $dbaPass, $databaseName, $template['db_name'], $resourceRef, $incarnation, $recoveryGen);

        $resourceObj = (object) [
            'resource_ref' => $resourceRef,
            'incarnation' => $incarnation,
            'recovery_generation' => $recoveryGen,
            'database_name' => $databaseName,
            'cluster_id' => $clusterId,
            'route_revision' => '1',
        ];
        $ownerRow = [
            'id' => $identityId,
            'primary_email' => $email,
            'phone' => null,
            'full_name' => $fullName,
            'default_locale' => $locale,
            'timezone' => $timezone,
        ];

        $maintPdo = $this->connectPg($host, $port, $databaseName, 'crm_core_maintenance', $maintPass, $sslmode);
        $primaryCompanyId = (new TenantInitialSeeder())->seed($maintPdo, $resourceObj, $provisionCmd, $ownerRow, $signedSnapshot, $extraRoles);
        unset($maintPdo);

        $runtimePdo = $this->connectPg($host, $port, $databaseName, 'crm_core_runtime', $runtimePass, $sslmode);
        (new PostCloneVerifier(new SchemaDigestCalculator()))->verify($runtimePdo, $resourceObj);
        unset($runtimePdo);

        $controlPdo->beginTransaction();
        try {
            $controlPdo->prepare("UPDATE provisioning.tenant_pg_resources SET status = 'active', updated_at = pg_catalog.clock_timestamp() WHERE resource_ref = ?")
                ->execute([$resourceRef]);

            $controlPdo->prepare(<<<'SQL'
                INSERT INTO provisioning.cp_control_routes (
                    account_id, cluster_id, database_name, incarnation, route_revision, recovery_generation, route_state, pooler_dsn_ref, direct_dsn_ref
                ) VALUES (?, ?, ?, ?, '1', ?, 'active', ?, ?)
                SQL)->execute([$accountId, $clusterId, $databaseName, $incarnation, $recoveryGen, $poolerRef, $directRef]);

            $controlPdo->prepare(<<<'SQL'
                INSERT INTO identity.cp_identity_accounts (identity_id, account_id, membership_status, is_owner, last_company_id)
                VALUES (?, ?, 'active', true, ?)
                ON CONFLICT (identity_id, account_id) DO UPDATE SET membership_status = 'active', last_company_id = EXCLUDED.last_company_id
                SQL)->execute([$identityId, $accountId, $primaryCompanyId]);

            $controlPdo->prepare("UPDATE provisioning.cp_accounts SET status = 'active', activated_at = pg_catalog.now(), updated_at = pg_catalog.now() WHERE id = ?")
                ->execute([$accountId]);

            $controlPdo->prepare('UPDATE provisioning.tenant_pg_clusters SET database_count = database_count + 1 WHERE id = ?')
                ->execute([$clusterId]);

            $controlPdo->commit();
        } catch (Throwable $failure) {
            if ($controlPdo->inTransaction()) {
                $controlPdo->rollBack();
            }
            throw $failure;
        }

        $publisher->publish([
            'account_id' => $accountId,
            'cluster_id' => $clusterId,
            'database_name' => $databaseName,
            'incarnation' => $incarnation,
            'route_revision' => '1',
            'recovery_generation' => $recoveryGen,
            'host' => $routeHost,
            'port' => $routePort,
            'slug' => $slug,
            'display_name' => $accountName,
            'subdomain_host' => $domain,
        ]);

        $this->emitOutput([
            'status' => 'provisioned',
            'account_id' => $accountId,
            'company_id' => $primaryCompanyId,
            'slug' => $slug,
            'domain' => $domain,
            'database' => $databaseName,
            'owner_identity_id' => $identityId,
            'email' => $email,
            'roles' => array_merge(['company_owner'], $extraRoles),
        ]);

        return self::SUCCESS;
    }

    private function ensureControlAnchor(PDO $control): string
    {
        $gen = $control->query('SELECT recovery_generation FROM provisioning.tenant_pg_control WHERE id = 1')->fetchColumn();
        if (is_string($gen) && $gen !== '') {
            return $gen;
        }
        $gen = bin2hex(random_bytes(16));
        $control->prepare('INSERT INTO provisioning.tenant_pg_control (id, recovery_generation) VALUES (1, ?) ON CONFLICT (id) DO NOTHING')
            ->execute([$gen]);

        return (string) $control->query('SELECT recovery_generation FROM provisioning.tenant_pg_control WHERE id = 1')->fetchColumn();
    }

    private function ensureCluster(PDO $control, string $requestedClusterId, int $templateVersion): string
    {
        if ($requestedClusterId !== '') {
            $control->prepare(<<<'SQL'
                INSERT INTO provisioning.tenant_pg_clusters (id, status, template_version, database_count, capacity)
                VALUES (?, 'active', ?, 0, 500)
                ON CONFLICT (id) DO NOTHING
                SQL)->execute([$requestedClusterId, $templateVersion]);

            return $requestedClusterId;
        }

        $existing = $control->query("SELECT id FROM provisioning.tenant_pg_clusters WHERE status = 'active' ORDER BY capacity DESC LIMIT 1")->fetchColumn();
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $clusterId = UuidV7::generate();
        $control->prepare("INSERT INTO provisioning.tenant_pg_clusters (id, status, template_version, database_count, capacity) VALUES (?, 'active', ?, 0, 500)")
            ->execute([$clusterId, $templateVersion]);

        return $clusterId;
    }

    /** @return array{id: string, version: int, db_name: string, schema_hash: string} */
    private function loadSealedTemplate(PDO $control, int $version): array
    {
        $stmt = $control->prepare("SELECT id, version, db_name, schema_hash FROM provisioning.tenant_pg_templates WHERE version = ? AND status IN ('active', 'published') LIMIT 1");
        $stmt->execute([$version]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            $row = $control->query("SELECT id, version, db_name, schema_hash FROM provisioning.tenant_pg_templates WHERE version = {$version} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        }
        if (!is_array($row)) {
            throw new RuntimeException("Sealed template version {$version} not found in provisioning.tenant_pg_templates. Run flexcrm:template:build first.");
        }

        return $row;
    }

    /** @return ?array<string, mixed> */
    private function findExistingAccountBySlug(PDO $control, string $slug): ?array
    {
        $stmt = $control->prepare(<<<'SQL'
            SELECT a.id AS account_id, a.owner_identity_id, a.org_mode, a.base_plan_version, a.policy_epoch,
                   r.cluster_id, r.database_name, r.incarnation, r.route_revision, r.recovery_generation
              FROM provisioning.cp_accounts a
              JOIN provisioning.cp_control_routes r ON r.account_id = a.id
             WHERE a.slug = ? AND a.status = 'active' AND a.deleted_at IS NULL
             LIMIT 1
            SQL);
        $stmt->execute([$slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function ensureIdentity(PDO $control, string $email, string $fullName, string $hash, string $locale, string $timezone): string
    {
        $stmt = $control->prepare("SELECT id FROM identity.cp_identities WHERE email_normalized = pg_catalog.lower(pg_catalog.btrim(?)) AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$email]);
        $existingId = $stmt->fetchColumn();
        if (is_string($existingId) && $existingId !== '') {
            $control->prepare("UPDATE identity.cp_identities SET password_hash = COALESCE(password_hash, ?), status = 'active', email_verified_at = COALESCE(email_verified_at, pg_catalog.now()), updated_at = pg_catalog.now() WHERE id = ?")
                ->execute([$hash, $existingId]);

            return $existingId;
        }

        $id = UuidV7::generate();
        $control->prepare(<<<'SQL'
            INSERT INTO identity.cp_identities (
                id, primary_email, email_verified_at, password_hash, mfa_enabled, full_name, default_locale, timezone, status, profile_version, global_revocation_epoch
            ) VALUES (?, ?, pg_catalog.now(), ?, false, ?, ?, ?, 'active', 1, 1)
            SQL)->execute([$id, $email, $hash, $fullName, substr($locale, 0, 2) ?: 'ru', $timezone]);

        return $id;
    }

    private function syncExistingIdentityPassword(PDO $control, string $identityId, string $email, string $fullName, string $hash): void
    {
        $control->prepare(<<<'SQL'
            UPDATE identity.cp_identities
               SET password_hash = COALESCE(password_hash, ?),
                   email_verified_at = COALESCE(email_verified_at, pg_catalog.now()),
                   status = 'active',
                   full_name = COALESCE(NULLIF(full_name, ''), ?),
                   updated_at = pg_catalog.now()
             WHERE id = ?
            SQL)->execute([$hash, $fullName, $identityId]);
    }

    private function ensureDomain(PDO $control, string $accountId, string $domain, string $baseDomain): void
    {
        $kind = str_ends_with($domain, '.'.$baseDomain) || str_contains($domain, '.localhost') ? 'subdomain' : 'custom';
        $control->prepare(<<<'SQL'
            INSERT INTO provisioning.cp_domains (id, account_id, hostname, kind, is_primary, verified_at, tls_status)
            VALUES (?, ?, ?, ?, true, pg_catalog.now(), 'active')
            ON CONFLICT (hostname_normalized) DO NOTHING
            SQL)->execute([UuidV7::generate(), $accountId, $domain, $kind]);
    }

    private function cloneAndStampTenantDb(
        PDO $controlPdo,
        string $host,
        string $port,
        string $sslmode,
        string $dbaUser,
        string $dbaPass,
        string $databaseName,
        string $templateDb,
        string $resourceRef,
        string $incarnation,
        string $recoveryGen,
    ): void {
        if (PostgresClusterProbe::database($controlPdo, $databaseName) === null) {
            $controlPdo->exec("CREATE DATABASE \"{$databaseName}\" TEMPLATE \"{$templateDb}\" STRATEGY WAL_LOG ALLOW_CONNECTIONS false");
        }
        $controlPdo->exec("REVOKE ALL ON DATABASE \"{$databaseName}\" FROM PUBLIC");
        $controlPdo->exec("ALTER DATABASE \"{$databaseName}\" ALLOW_CONNECTIONS true");
        $controlPdo->exec("GRANT CONNECT ON DATABASE \"{$databaseName}\" TO ".self::CONNECT_ROLES);

        $tenantDba = $this->connectPg($host, $port, $databaseName, $dbaUser, $dbaPass, $sslmode);
        $tenantDba->beginTransaction();
        try {
            $tenantDba->exec('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
            $tenantDba->exec('SET LOCAL ROLE cp_owner');
            $update = $tenantDba->prepare("UPDATE public.tenant_binding SET protocol = 'tenant.binding/1', resource_ref = ?, incarnation = ?, recovery_generation = ? WHERE singleton AND owner_id = 'tenant-postgres'");
            $update->execute([$resourceRef, $incarnation, $recoveryGen]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Could not stamp public.tenant_binding in cloned tenant database.');
            }
            $tenantDba->commit();
        } catch (Throwable $failure) {
            if ($tenantDba->inTransaction()) {
                $tenantDba->rollBack();
            }
            throw $failure;
        }
    }

    private function refreshTenantEntitlementRow(
        string $host,
        string $port,
        string $databaseName,
        string $sslmode,
        string $maintPass,
        string $accountId,
        string $orgMode,
        string $planVersion,
        array $snapshot,
    ): void {
        $maint = $this->connectPg($host, $port, $databaseName, 'crm_core_maintenance', $maintPass, $sslmode);
        $maint->beginTransaction();
        try {
            $maint->prepare("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true), pg_catalog.set_config('flexcrm.company_mode', 'system', true)")
                ->execute([$accountId]);
            $maint->prepare(<<<'SQL'
                UPDATE org.org_entitlement_cache
                   SET org_mode = ?,
                       base_plan_version = ?,
                       payload_json = ?::jsonb,
                       payload_jcs = ?,
                       key_id = ?,
                       ed25519_sig = ?,
                       issued_at = ?,
                       expires_at = ?,
                       stale_until = ?
                 WHERE id = 1 AND account_id = ?
                SQL)->execute([
                $orgMode === 'holding' ? 'holding' : 'single',
                $planVersion,
                $snapshot['payload'],
                $snapshot['payload'],
                $snapshot['key_id'],
                $snapshot['signature'],
                $snapshot['issued_at'],
                $snapshot['expires_at'],
                $snapshot['stale_until'],
                $accountId,
            ]);
            $maint->commit();
        } catch (Throwable $failure) {
            if ($maint->inTransaction()) {
                $maint->rollBack();
            }
            throw $failure;
        }
    }

    private function republishAllActive(
        PDO $controlPdo,
        TenantRoutePublisher $publisher,
        TenantEntitlementSnapshotSigner $signer,
        string $host,
        string $port,
        string $sslmode,
        string $maintPass,
        string $routeHost,
        int $routePort,
    ): int {
        $rows = $controlPdo->query(<<<'SQL'
            SELECT a.id AS account_id, a.slug, a.org_mode, a.base_plan_version, a.policy_epoch,
                   r.cluster_id, r.database_name, r.incarnation, r.route_revision, r.recovery_generation,
                   COALESCE(d.hostname, '') AS subdomain_host
              FROM provisioning.cp_accounts a
              JOIN provisioning.cp_control_routes r ON r.account_id = a.id
              LEFT JOIN provisioning.cp_domains d ON d.account_id = a.id AND d.is_primary = true
             WHERE a.status = 'active' AND a.deleted_at IS NULL AND r.route_state = 'active'
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $snapshot = $signer->sign($row['account_id'], (int) $row['policy_epoch'], $row['org_mode'], $row['base_plan_version']);
            $this->refreshTenantEntitlementRow($host, $port, $row['database_name'], $sslmode, $maintPass, $row['account_id'], $row['org_mode'], $row['base_plan_version'], $snapshot);
            $snapshotV2 = $signer->signV2($row['account_id'], (int) $row['policy_epoch'], $row['org_mode'], $row['base_plan_version']);
            $snapshotV1Redis = $signer->signV1Redis($row['account_id'], (int) $row['policy_epoch'], $row['org_mode'], $row['base_plan_version']);
            $this->publishSnapshotV2ToRedis($row['account_id'], (int) $row['policy_epoch'], $snapshotV2, $snapshotV1Redis);
            $publisher->publish([
                'account_id' => $row['account_id'],
                'cluster_id' => $row['cluster_id'],
                'database_name' => $row['database_name'],
                'incarnation' => $row['incarnation'],
                'route_revision' => $row['route_revision'],
                'recovery_generation' => $row['recovery_generation'],
                'host' => $routeHost,
                'port' => $routePort,
                'slug' => $row['slug'],
                'display_name' => $row['slug'],
                'subdomain_host' => $row['subdomain_host'],
            ]);
        }

        return count($rows);
    }

    private function publishSnapshotV2ToRedis(string $accountId, int $policyEpoch, string $signedSnapshotV2Json, string $signedSnapshotV1RedisJson, int $ttlSeconds = 900): void
    {
        $redisHost = $this->envOr('REDIS_HOST', '127.0.0.1');
        $redisPort = (int) $this->envOr('REDIS_PORT', '6379');
        $redisPassword = getenv('REDIS_PASSWORD');

        $redis = new \Redis();
        $redis->connect($redisHost, $redisPort, 2.0);
        if (is_string($redisPassword) && $redisPassword !== '') {
            $redis->auth($redisPassword);
        }
        $redis->select(0);
        $baseKey = sprintf('{ent:%s}:snapshot:v2', $accountId);
        foreach (['', 'crm_', 'comms_'] as $prefix) {
            $redis->setEx($prefix.$baseKey, max(1, $ttlSeconds), $signedSnapshotV2Json);
        }
        $redis->select(1);
        $redis->setEx('central_ent:snap:v1:'.$accountId, max(1, $ttlSeconds), $signedSnapshotV1RedisJson);
        $redis->setEx('central_ent:epoch:v1:'.$accountId, max(1, $ttlSeconds), (string) $policyEpoch);
        $redis->close();
    }

    private function buildCommand(
        string $identityId,
        string $email,
        string $fullName,
        string $locale,
        string $timezone,
        string $slug,
        string $displayName,
        string $orgMode,
        string $companyName,
        string $planVersion,
    ): ProvisionAccountCommand {
        $payload = [
            'operation_id' => UuidV7::generate(),
            'signup_key' => 'cli:'.$slug,
            'owner' => [
                'identity_id' => $identityId,
                'email' => $email,
                'full_name' => $fullName,
                'locale' => $locale,
                'timezone' => $timezone,
            ],
            'account' => [
                'slug' => $slug,
                'display_name' => $displayName,
                'org_mode' => $orgMode === 'holding' ? 'holding' : 'single',
                'initial_companies' => [[
                    'name' => $companyName,
                    'kind' => $orgMode === 'holding' ? 'holding_root' : 'legal_entity',
                    'is_primary' => true,
                ]],
            ],
            'entitlements' => [
                'base_plan_version' => $planVersion,
                'funding_mode' => 'pre_billing_stub',
                'vertical_slots' => [],
                'quota_overrides' => (object) [],
            ],
            'scenario_preset' => null,
            'is_sim_resource' => false,
        ];

        $jcs = new JcsCanonicalizer();
        $canonical = $jcs->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR), zeroFloat: true);

        return ProvisionAccountCommand::fromCanonical(
            $canonical,
            static fn (array $proj): string => JcsDigest::ofCanonical(
                $jcs->canonicalize(json_encode($proj, JSON_THROW_ON_ERROR), zeroFloat: true),
            )->value,
        );
    }

    private function connectPg(string $host, string $port, string $database, string $user, string $password, string $sslmode): PDO
    {
        return new PDO(
            "pgsql:host={$host};port={$port};dbname={$database};sslmode={$sslmode};connect_timeout=5",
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

    private function resolveCliSslMode(): string
    {
        $envMode = getenv('DB_SSLMODE');
        $mode = is_string($envMode) && $envMode !== '' ? $envMode : 'verify-full';
        if (in_array(getenv('APP_ENV') ?: 'production', ['production', 'staging'], true)
            && !in_array($mode, ['require', 'verify-ca', 'verify-full'], true)) {
            throw new RuntimeException("Insecure DB_SSLMODE '{$mode}' is not permitted in production/staging.");
        }

        return $mode;
    }

    private function resolveValue(string $option, string $envKey): string
    {
        $val = $this->option($option);
        if (is_string($val) && trim($val) !== '') {
            return trim($val);
        }
        $env = getenv($envKey);

        return is_string($env) ? trim($env) : '';
    }

    private function envOr(string $key, string $fallback): string
    {
        $val = getenv($key);

        return is_string($val) && trim($val) !== '' ? trim($val) : $fallback;
    }

    /** @param array<string, mixed> $result */
    private function emitOutput(array $result): void
    {
        if ((bool) $this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return;
        }
        $this->info('Tenant provisioning result: '.json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
