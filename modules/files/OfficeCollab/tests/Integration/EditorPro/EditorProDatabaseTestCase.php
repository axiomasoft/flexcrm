<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests\EditorPro;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\DocumentVault\Tests\VaultAclDatabaseTestCase;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Str;
use PDO;

abstract class EditorProDatabaseTestCase extends VaultAclDatabaseTestCase
{
    protected const string COMMENTER = '0194f3a0-0005-7000-8000-000000000010';
    protected const string EDITOR = '0194f3a0-0005-7000-8000-000000000011';
    protected const string BLOCK = 'editor-pro-paragraph';
    protected const string TEXT = 'Editor Pro fixture text';
    protected const int SCHEMA = 2;

    protected function actor(): User
    {
        return (new class extends User {
            public function getMorphClass(): string
            {
                return 'org_user';
            }

            public function can($abilities, $arguments = []): bool
            {
                return false;
            }
        })->setKeyType('string')->forceFill(['id' => FilesTestScope::ACTOR]);
    }

    /** @return array{node: string, document: string, drive: string} */
    protected function seedDocument(ScopeContext $scope): array
    {
        $company = $scope->scopeId;
        $directory = new PDO(
            getenv('FILES_RLS_TEST_DSN') ?: throw new \RuntimeException('A Files test DSN is required.'),
            'office_files_worker',
            getenv('FILES_WORKER_TEST_PASSWORD') ?: throw new \RuntimeException('A Files worker test credential is required.'),
        );
        $directory->beginTransaction();
        try {
            $directory->prepare("SELECT set_config('flexcrm.company_id', ?, true), set_config('flexcrm.visible_company_ids', ?, true)")
                ->execute([$company, '{'.$company.'}']);
            $directory->prepare('INSERT INTO files.ref_org_companies (company_id, id, synced_at) VALUES (?, ?, now()) ON CONFLICT DO NOTHING')
                ->execute([$company, $company]);
            $directory->prepare('INSERT INTO files.ref_org_users (company_id, id, synced_at) VALUES (?, ?, now()) ON CONFLICT DO NOTHING')
                ->execute([$company, FilesTestScope::ACTOR]);
            $roles = $directory->prepare("INSERT INTO files.ref_acc_roles VALUES (?, ?, 'editor-pro-fixture', now()) ON CONFLICT DO NOTHING");
            foreach ([self::COMMENTER, self::EDITOR] as $role) {
                $roles->execute([$company, $role]);
            }
            $directory->commit();
        } finally {
            if ($directory->inTransaction()) {
                $directory->rollBack();
            }
        }

        return $this->app->make(OfficeFilesTransactionContext::class)->run($this->runtimeConnection(), $scope, static function (Connection $db) use ($company): array {
            ['drive' => $drive, 'root' => $root] = self::seedDrive($db, $company);
            $node = (string) Str::uuid7();
            $document = (string) Str::uuid7();
            self::seedNode($db, $company, $drive, $node, $root, 'document');
            $db->table('files.v_documents')->insert([
                'id' => $document, 'tenant_id' => $company, 'node_id' => $node, 'type' => 'vaulter/rich-text',
                'schema_version' => self::SCHEMA, 'write_mode' => 'snapshot', 'updated_at' => now(),
            ]);
            $content = json_encode(['type' => 'doc', 'content' => [[
                'type' => 'paragraph', 'attrs' => ['blockId' => self::BLOCK],
                'content' => [['type' => 'text', 'text' => self::TEXT]],
            ]]], JSON_THROW_ON_ERROR);
            $db->table('files.v_document_payloads')->insert([
                'document_id' => $document, 'content' => $content, 'content_hash' => hash('sha256', $content),
                'content_size' => strlen($content),
            ]);
            foreach ([self::COMMENTER => 'commenter', self::EDITOR => 'writer'] as $role => $grant) {
                $db->table('files.v_node_grants')->insert([
                    'id' => (string) Str::uuid7(), 'tenant_id' => $company, 'node_id' => $root, 'subject_type' => 'acc_role',
                    'subject_id' => $role, 'role_key' => $grant, 'role_version' => 1, 'scope' => 'subtree',
                ]);
            }

            return compact('node', 'document', 'drive');
        });
    }
}
