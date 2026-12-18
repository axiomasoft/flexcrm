<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use PDO;
use RuntimeException;
use Throwable;

class TenantInitialSeeder
{
    /** @param list<string> $extraRoleCodes */
    public function seed(
        PDO $db,
        object $resource,
        ProvisionAccountCommand $command,
        array $owner,
        array $snapshot,
        array $extraRoleCodes = [],
    ): string
    {
        if ($db->inTransaction() || $db->query('SELECT current_user')->fetchColumn() !== 'crm_core_maintenance'
            || $db->query('SELECT pg_catalog.current_database()')->fetchColumn() !== $resource->database_name
            || PostCloneVerifier::readMarker($db) !== PostCloneVerifier::expected($resource)) {
            throw new RuntimeException('Seeding requires a verified maintenance connection.');
        }
        $accountId = substr($resource->resource_ref, strlen('account:'));
        $db->beginTransaction();
        try {
            $gucs = $db->prepare(<<<'SQL'
                SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                       pg_catalog.set_config('flexcrm.company_id', '', true),
                       pg_catalog.set_config('flexcrm.actor_id', ?, true),
                       pg_catalog.set_config('flexcrm.active_role_id', '', true),
                       pg_catalog.set_config('flexcrm.company_mode', 'system', true),
                       pg_catalog.set_config('flexcrm.visible_company_ids', '{}', true)
                SQL);
            $gucs->execute([$accountId, $owner['id']]);
            $this->assertEmpty($db);
            $this->insertOwner($db, $owner);
            $primary = $this->insertCompanies($db, $command, $owner['id']);
            $this->insertSnapshot($db, $accountId, $command, $snapshot);
            (new TenantAccessInitialSeeder())->seed($db, $accountId, $primary, $owner['id'], $extraRoleCodes);
            $this->recordInitialFilesDirectory($db, $accountId, $owner['id'], $resource);
            $db->commit();

            return $primary;
        } catch (Throwable $failure) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $failure;
        }
    }

    private function recordInitialFilesDirectory(PDO $db, string $account, string $owner, object $resource): void
    {
        $assignments = $db->prepare(<<<'SQL'
            SELECT a.id, a.company_id, a.role_id, r.slug, r.role_revision
              FROM access.acc_user_role_assignments a JOIN access.roles r ON r.id=a.role_id
              JOIN org.org_company_members m ON m.company_id=a.company_id AND m.user_id=a.principal_id
             WHERE a.principal_type='user' AND a.principal_id=? AND a.revoked_at IS NULL
               AND m.deleted_at IS NULL AND r.deleted_at IS NULL AND NOT r.is_archived
             ORDER BY a.company_id, a.id
            SQL);
        $assignments->execute([$owner]);
        $insert = $db->prepare(<<<'SQL'
            INSERT INTO org.files_directory_intents
                (id,account_id,company_id,user_id,assignment_id,role_id,role_slug,role_revision,incarnation,recovery_generation)
            VALUES (?,?,?,?,?,?,?,?,?,?)
            SQL);
        foreach ($assignments->fetchAll(PDO::FETCH_ASSOC) as $assignment) {
            $insert->execute([UuidV7::generate(), $account, $assignment['company_id'], $owner, $assignment['id'],
                $assignment['role_id'], $assignment['slug'], $assignment['role_revision'], $resource->incarnation, $resource->recovery_generation]);
        }
    }

    private function assertEmpty(PDO $db): void
    {
        $exists = $db->query(<<<'SQL'
            SELECT EXISTS (SELECT 1 FROM org.org_users)
                OR EXISTS (SELECT 1 FROM org.org_companies)
                OR EXISTS (SELECT 1 FROM org.org_departments)
                OR EXISTS (SELECT 1 FROM org.org_company_members)
                OR EXISTS (SELECT 1 FROM org.org_entitlement_cache)
            SQL)->fetchColumn();
        if ($exists !== false) {
            throw new RuntimeException('Refusing to patch a previously seeded tenant.');
        }
    }

    private function insertOwner(PDO $db, array $owner): void
    {
        $db->prepare(<<<'SQL'
            INSERT INTO org.org_users (id, email, phone, full_name, locale, timezone, is_company_owner)
            VALUES (?, ?, ?, ?, ?, ?, true)
            SQL)->execute([$owner['id'], $owner['primary_email'], $owner['phone'], $owner['full_name'], $owner['default_locale'], $owner['timezone']]);
    }

    private function insertCompanies(PDO $db, ProvisionAccountCommand $command, string $ownerId): string
    {
        $companies = $command->companies();
        $primary = $companies[0];
        foreach ($companies as $company) {
            if ($company->is_primary ?? false) {
                $primary = $company;
            }
        }
        $insertCompany = $db->prepare(<<<'SQL'
            INSERT INTO org.org_companies
                (id, parent_company_id, label, kind, name, inn, kpp, ogrn, is_holding_root, is_primary, path)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?::boolean, ?::boolean, ?::ext.ltree)
            SQL);
        $insertMember = $db->prepare(<<<'SQL'
            INSERT INTO org.org_company_members (company_id, user_id, is_default) VALUES (?, ?, ?::boolean)
            SQL);
        $insertDepartment = $db->prepare(<<<'SQL'
            INSERT INTO org.org_departments (id, company_id, label, name, code, head_user_id, path)
            VALUES (?, ?, ?, ?, 'root', ?, ?::ext.ltree)
            SQL);

        $parents = [];
        $primaryId = null;
        foreach ($companies as $company) {
            $id = UuidV7::generate();
            $label = 'c_'.str_replace('-', '', $id);
            $parent = isset($company->parent_code) ? $parents[$company->parent_code] : null;
            $path = $parent === null ? $label : $parent['path'].'.'.$label;
            $isPrimary = $company === $primary;
            $kind = $company->kind === 'sole_proprietor' ? 'legal_entity' : $company->kind;
            $insertCompany->execute([
                $id, $parent['id'] ?? null, $label, $kind, $company->name, $company->inn ?? null, $company->kpp ?? null,
                $company->ogrn ?? null, $kind === 'holding_root' ? 'true' : 'false', $isPrimary ? 'true' : 'false', $path,
            ]);
            $insertMember->execute([$id, $ownerId, $isPrimary ? 'true' : 'false']);
            $department = UuidV7::generate();
            $departmentLabel = 'd_'.str_replace('-', '', $department);
            $insertDepartment->execute([$department, $id, $departmentLabel, $company->name, $ownerId, $departmentLabel]);
            if (isset($company->code)) {
                $parents[$company->code] = ['id' => $id, 'path' => $path];
            }
            if ($isPrimary) {
                $primaryId = $id;
            }
        }

        return $primaryId ?? throw new RuntimeException('Initial primary company is missing.');
    }

    private function insertSnapshot(PDO $db, string $accountId, ProvisionAccountCommand $command, array $snapshot): void
    {
        $db->prepare(<<<'SQL'
            INSERT INTO org.org_entitlement_cache (
                account_id, policy_epoch, base_plan_version, org_mode, payload_json, payload_jcs,
                key_id, ed25519_sig, issued_at, expires_at, stale_until
            ) VALUES (?, 1, ?, ?, ?::jsonb, ?, ?, ?, ?, ?, ?)
            SQL)->execute([
                $accountId, $command->entitlements->base_plan_version, $command->account->org_mode, $snapshot['payload'],
                $snapshot['payload'], $snapshot['key_id'], $snapshot['signature'], $snapshot['issued_at'],
                $snapshot['expires_at'], $snapshot['stale_until'],
            ]);
    }
}
