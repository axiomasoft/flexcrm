<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\SchemaDigestCalculator;
use FlexCrm\Modules\Provisioning\Infrastructure\Templates\SchemaDigestCalculator as SignedSchemaDigest;
use PDO;
use RuntimeException;
use Tenant\Postgres\Internal\Binding\PostgresBindingChecks;
use Throwable;

final readonly class PostCloneVerifier
{
    private const string MARKER = 'SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding';

    public function __construct(private SchemaDigestCalculator $digest) {}

    /** @return array<string, string> */
    public function template(PDO $pdo, string $name, int $version, string $expectedHash): array
    {
        $pdo->beginTransaction();
        try {
            $pdo->exec('SET LOCAL ROLE cp_owner');
            $marker = self::readMarker($pdo);
            $canonical = $marker['protocol'] === 'tenant.binding/1' && $marker['resource_ref'] === 'template:'.$name;
            // P2.3 published this marker format. Accept it only on the exact verified template.
            $legacy = $marker['protocol'] === 'tenant-postgres/v1' && $marker['resource_ref'] === 'template:v'.$version;
            if ((!$canonical && !$legacy) || $marker['owner_id'] !== 'tenant-postgres'
                || preg_match(ProvisionAccountCommand::UUID_V7, $marker['incarnation']) !== 1
                || preg_match('/\A[0-9a-f]{32}\z/', $marker['recovery_generation']) !== 1) {
                throw new RuntimeException('Template marker does not match the catalog.');
            }
            self::assertPublicSurface($pdo);
            $tables = $pdo->query(<<<'SQL'
                SELECT count(*) FROM pg_catalog.pg_class c
                JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = 'org' AND c.relkind = 'r' AND c.relname IN (
                    'org_companies', 'org_users', 'org_departments', 'org_company_members', 'org_entitlement_cache'
                )
                SQL)->fetchColumn();
            if ((int) $tables !== 5) {
                throw new RuntimeException('Template schema does not match the qualified P2.6 catalog.');
            }
            $this->assertSchemaHash($pdo, $expectedHash);
            $pdo->commit();

            return $marker;
        } catch (Throwable $failure) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $failure;
        }
    }

    public function assertSchemaHash(PDO $pdo, string $expectedHash): void
    {
        // GoldenTemplateBuilder fingerprints the catalog with the direct connection's standard path.
        $pdo->exec('SET search_path = "$user", public');
        $failed = false;
        try {
            if (!hash_equals($expectedHash, $this->digest->calculateTenantPostgresCatalogHash($pdo))) {
                throw new RuntimeException('Database schema does not match the qualified template.');
            }
        } catch (Throwable $failure) {
            $failed = true;
            throw $failure;
        } finally {
            try {
                $pdo->exec('SET search_path = pg_catalog, pg_temp');
            } catch (Throwable $cleanupFailure) {
                if (!$failed) {
                    throw $cleanupFailure;
                }
            }
        }
    }

    /** @param array<string, string> $trustedKeys */
    public function verifySealedClone(PDO $pdo, int $version, array $trustedKeys): void
    {
        self::assertPublicSurface($pdo);
        $proof = $pdo->query(<<<'SQL'
            SELECT template_version, schema_digest, schema_digest_signature, signing_kid
              FROM public.tenant_binding
             WHERE singleton AND plane_kind = 'tenant_template' AND account_id IS NULL
            SQL)->fetch(PDO::FETCH_ASSOC);
        if (!is_array($proof) || (int) $proof['template_version'] !== $version
            || !is_string($proof['schema_digest']) || !is_string($proof['schema_digest_signature']) || !is_string($proof['signing_kid'])) {
            throw new RuntimeException('Clone has no signed binding for the requested template version.');
        }
        (new SignedSchemaDigest())->verifySignedDigest($pdo, $proof['schema_digest'], $proof['schema_digest_signature'], $proof['signing_kid'], $trustedKeys);
    }

    /** @return array<string, string> */
    public static function readMarker(PDO $pdo, bool $lock = false): array
    {
        $rows = $pdo->query(self::MARKER.($lock ? ' FOR UPDATE' : ''))->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            throw new RuntimeException('Expected exactly one tenant binding marker.');
        }

        return $rows[0];
    }

    /** @return array<string, string> */
    public static function expected(object $resource): array
    {
        return [
            'protocol' => 'tenant.binding/1', 'owner_id' => 'tenant-postgres', 'resource_ref' => $resource->resource_ref,
            'incarnation' => $resource->incarnation, 'recovery_generation' => $resource->recovery_generation,
        ];
    }

    public function verify(PDO $runtime, object $resource): void
    {
        if ($runtime->query('SELECT current_user')->fetchColumn() !== 'crm_core_runtime'
            || $runtime->query('SELECT pg_catalog.current_database()')->fetchColumn() !== $resource->database_name) {
            throw new RuntimeException('The negative probe requires a direct runtime login.');
        }
        PostgresBindingChecks::verifyPdo($runtime, $resource->resource_ref, $resource->incarnation, $resource->recovery_generation);
        self::assertPublicSurface($runtime);

        // A fresh non-privileged session with no account or company GUCs must see zero seeded rows.
        $rows = $runtime->query(<<<'SQL'
            SELECT (SELECT count(*) FROM org.org_users)
                 + (SELECT count(*) FROM org.org_companies)
                 + (SELECT count(*) FROM org.org_departments)
                 + (SELECT count(*) FROM org.org_company_members)
            SQL)->fetchColumn();
        if ((int) $rows !== 0) {
            throw new RuntimeException('Runtime RLS exposed tenant rows to an unbound session.');
        }
    }

    private static function assertPublicSurface(PDO $pdo): void
    {
        $relations = $pdo->query(<<<'SQL'
            SELECT c.relname FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm', 'f')
            SQL)->fetchAll(PDO::FETCH_COLUMN);
        if ($relations !== ['tenant_binding']) {
            throw new RuntimeException('Unexpected relations in the public schema.');
        }
    }
}
