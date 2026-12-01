<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Tests;

use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[Group('live-postgres')]
final class RenderIdempotencyTariffAndRlsTest extends TestCase
{
    public function testRuntimeCannotReadAnotherCompanyOrAdmitTheSameKeyTwice(): void
    {
        $db = new PDO(
            getenv('FILES_RLS_TEST_DSN') ?: throw new RuntimeException('An isolated PG 19 test DSN is required.'),
            'office_files_runtime',
            getenv('FILES_RLS_TEST_PASSWORD') ?: throw new RuntimeException('A test runtime credential is required.'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        self::assertGreaterThanOrEqual(190000, (int) $db->query('SHOW server_version_num')->fetchColumn());
        self::assertSame('office_files_runtime', $db->query('SELECT current_user')->fetchColumn());
        self::assertFalse($db->query('SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user')->fetchColumn());

        $db->beginTransaction();
        try {
            $company = FilesTestScope::COMPANY;
            $this->setCompany($db, $company);
            $template = (string) Str::uuid7();
            $version = (string) Str::uuid7();
            $db->prepare("INSERT INTO files.doc_templates (id, company_id, code, title, engine, entity_scope, created_by_user_id)
                VALUES (?, ?, ?, 'Render RLS fixture', 'typst_system', 'test', ?)")
                ->execute([$template, $company, $template, FilesTestScope::ACTOR]);
            $db->prepare('INSERT INTO files.doc_template_versions
                (id, company_id, template_id, version_no, source_node_id, source_revision_id, source_blob_sha256, created_by_user_id)
                VALUES (?, ?, ?, 1, ?, ?, ?, ?)')
                ->execute([$version, $company, $template, (string) Str::uuid7(), (string) Str::uuid7(), hash('sha256', 'fixture'), FilesTestScope::ACTOR]);
            $idempotencyKey = 'jcs-sha256-v1:'.hash('sha256', $template);
            $insert = $db->prepare("INSERT INTO files.doc_render_jobs
                (company_id, template_id, template_version_id, idempotency_key, request_fingerprint, target_drive_id,
                    target_folder_node_id, output_format, data_snapshot_jcs, data_snapshot_sha256, requested_by_user_id, requested_active_role)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'pdf_a2b', '{}', ?, ?, ?) ON CONFLICT (company_id, idempotency_key) DO NOTHING RETURNING id");
            $values = [$company, $template, $version, $idempotencyKey, hash('sha256', $template), $template, $version,
                hash('sha256', '{}'), FilesTestScope::ACTOR, FilesTestScope::ROLE];
            $insert->execute($values);
            $job = $insert->fetchColumn();
            self::assertIsString($job);
            $insert->execute($values);
            self::assertFalse($insert->fetchColumn());
            self::assertSame($job, $db->query('SELECT id FROM files.doc_render_jobs WHERE idempotency_key = '.$db->quote($idempotencyKey))->fetchColumn());

            $this->setCompany($db, FilesTestScope::OTHER_COMPANY);
            foreach (['doc_templates' => $template, 'doc_template_versions' => $version, 'doc_render_jobs' => $job] as $table => $id) {
                $read = $db->prepare("SELECT count(*) FROM files.$table WHERE id = ?");
                $read->execute([$id]);
                self::assertSame(0, (int) $read->fetchColumn());
            }
            $db->exec('SAVEPOINT forbidden');
            try {
                $db->exec("UPDATE files.doc_render_jobs SET status = 'completed' WHERE false");
                self::fail('Runtime can change a worker-only job status.');
            } catch (PDOException $failure) {
                self::assertSame('42501', $failure->getCode());
            } finally {
                $db->exec('ROLLBACK TO SAVEPOINT forbidden');
            }
        } finally {
            $db->rollBack();
        }
    }

    private function setCompany(PDO $db, string $company): void
    {
        $db->prepare("SELECT
            pg_catalog.set_config('flexcrm.company_id', ?, true),
            pg_catalog.set_config('flexcrm.actor_id', ?, true),
            pg_catalog.set_config('flexcrm.active_role_id', ?, true),
            pg_catalog.set_config('flexcrm.visible_company_ids', ?, true)")
            ->execute([$company, FilesTestScope::ACTOR, FilesTestScope::ROLE, '{'.FilesTestScope::COMPANY.','.$company.'}']);
    }
}
