<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\Collab;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Collab\Application\Actions\ReadSceneSourceAction;
use FlexCrm\Modules\Collab\Application\Dtos\ReadSceneSourceInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\CanvasDocumentCodec;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\CanvasDocumentType;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('pg-integration')]
final class SceneSourceWireTest extends TestCase
{
    private ?PDO $adminPdo = null;
    private ?PDO $pdo = null;
    private ?Connection $db = null;
    private string $testDbName = '';

    protected function setUp(): void
    {
        parent::setUp();

        $host = getenv('TEST_PGHOST') ?: 'flexcrm-crmfunc-pg19';
        $port = getenv('TEST_PGPORT') ?: '5432';
        $user = getenv('TEST_PGUSERNAME') ?: 'postgres';
        $pass = getenv('TEST_PGPASSWORD') ?: 'testpass';
        $template = getenv('TEST_PGTEMPLATE') ?: 'template_flexcrm_v1';
        $runId = getenv('FLEXCRM_TEST_RUN_ID') ?: bin2hex(random_bytes(4));

        $this->testDbName = 'flexcrm_test_'.$runId.'_f56w_'.bin2hex(random_bytes(3));
        $this->adminPdo = new PDO(
            "pgsql:host={$host};port={$port};dbname=postgres",
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->adminPdo->exec('CREATE DATABASE "'.$this->testDbName.'" TEMPLATE "'.$template.'"');

        $this->pdo = new PDO(
            "pgsql:host={$host};port={$port};dbname={$this->testDbName}",
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->db = new PostgresConnection($this->pdo, $this->testDbName);
    }

    protected function tearDown(): void
    {
        $this->db = null;
        $this->pdo = null;
        if ($this->adminPdo !== null && $this->testDbName !== '') {
            $this->adminPdo->exec(
                "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '".$this->testDbName."' AND pid <> pg_backend_pid()"
            );
            $this->adminPdo->exec('DROP DATABASE IF EXISTS "'.$this->testDbName.'"');
        }
        $this->adminPdo = null;
        parent::tearDown();
    }

    public function testReadSceneSourceConfirmsShapeWithoutTextAndRejectsMissingOrCrossTenant(): void
    {
        self::assertNotNull($this->db);

        $tenantA = UuidV7::generate();
        $tenantB = UuidV7::generate();
        $driveId = UuidV7::generate();
        $rootNodeId = UuidV7::generate();
        $actorId = UuidV7::generate();
        $stickyId = UuidV7::generate();
        $missingId = UuidV7::generate();

        $this->seedDrive($tenantA, $driveId, $rootNodeId);
        $scene = [
            'schemaVersion' => 1,
            'objects' => [
                [
                    'id' => $stickyId,
                    'kind' => 'sticky',
                    'x' => 10,
                    'y' => 20,
                    'width' => 200,
                    'height' => 100,
                    'text' => 'CONFIDENTIAL_DEAL_SECRET',
                ],
            ],
        ];
        $content = (new CanvasDocumentCodec())->decode($scene, 1);
        $persisted = $this->persistCanvas($tenantA, $driveId, $rootNodeId, 'Wire Scene', $content->toArray(), $content->contentHash(), $content->sizeInBytes(), $actorId);

        $action = new ReadSceneSourceAction();

        // 1. Valid shape in tenantA returns confirmation WITHOUT text
        $input = ReadSceneSourceInput::fromArray([
            'kind' => 'canvas',
            'nodeId' => $persisted['node_id'],
            'objectId' => $stickyId,
        ]);
        $confirmed = $action->execute($this->db, $tenantA, $input, principalAccessEpoch: 3, roleRevision: 5);
        self::assertNotNull($confirmed);
        self::assertSame($persisted['revision_id'], $confirmed['revisionId']);
        self::assertSame(3, $confirmed['principalAccessEpoch']);
        self::assertSame(5, $confirmed['roleRevision']);
        self::assertStringNotContainsString('CONFIDENTIAL_DEAL_SECRET', json_encode($confirmed, JSON_THROW_ON_ERROR));

        // 2. Missing shape UUID is rejected
        $missingInput = new ReadSceneSourceInput($persisted['node_id'], $missingId);
        self::assertNull($action->execute($this->db, $tenantA, $missingInput, principalAccessEpoch: 3, roleRevision: 5));

        // 3. Cross-tenant lookup is rejected
        self::assertNull($action->execute($this->db, $tenantB, $input, principalAccessEpoch: 3, roleRevision: 5));
    }

    private function seedDrive(string $tenantId, string $driveId, string $rootNodeId): void
    {
        $this->pdo->prepare(
            "INSERT INTO files.v_drives (id, tenant_id, profile, owner_type, owner_id, name, created_at, updated_at)
             VALUES (?, ?, 'company', 'org_company', ?, 'Boards Drive', now(), now())"
        )->execute([$driveId, $tenantId, $tenantId]);

        $this->pdo->prepare(
            "INSERT INTO files.v_nodes (id, tenant_id, drive_id, parent_id, profile, kind, name, name_key, created_at, updated_at)
             VALUES (?, ?, ?, NULL, 'company', 'folder', 'Boards Drive', 'boards drive', now(), now())"
        )->execute([$rootNodeId, $tenantId, $driveId]);

        $this->pdo->prepare('UPDATE files.v_drives SET root_node_id = ? WHERE tenant_id = ? AND id = ?')
            ->execute([$rootNodeId, $tenantId, $driveId]);
    }

    /** @return array{node_id: string, document_id: string, revision_id: string} */
    private function persistCanvas(
        string $tenantId,
        string $driveId,
        string $parentId,
        string $name,
        array $content,
        string $contentHash,
        int $sizeBytes,
        string $actorId,
    ): array {
        $nodeId = UuidV7::generate();
        $documentId = UuidV7::generate();
        $revisionId = UuidV7::generate();
        $json = json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                "INSERT INTO files.v_nodes (id, tenant_id, drive_id, parent_id, profile, kind, name, name_key, size_bytes, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 'company', 'document', ?, ?, ?, now(), now())"
            )->execute([$nodeId, $tenantId, $driveId, $parentId, $name, strtolower($name), $sizeBytes]);

            $this->pdo->prepare(
                "INSERT INTO files.v_documents (id, tenant_id, node_id, type, schema_version, state_version, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 1, 1, now(), now())"
            )->execute([$documentId, $tenantId, $nodeId, CanvasDocumentType::KEY]);

            $this->pdo->prepare(
                "INSERT INTO files.v_document_revisions (id, tenant_id, document_id, number, status, type, schema_version, created_at)
                 VALUES (?, ?, ?, 1, 'committed', ?, 1, now())"
            )->execute([$revisionId, $tenantId, $documentId, CanvasDocumentType::KEY]);

            $this->pdo->prepare(
                "INSERT INTO files.v_document_revision_payloads (revision_id, tenant_id, content, content_hash, content_size)
                 VALUES (?, ?, ?::jsonb, ?, ?)"
            )->execute([$revisionId, $tenantId, $json, $contentHash, $sizeBytes]);

            $this->pdo->prepare(
                "INSERT INTO files.v_document_payloads (document_id, tenant_id, content, content_hash, content_size)
                 VALUES (?, ?, ?::jsonb, ?, ?)"
            )->execute([$documentId, $tenantId, $json, $contentHash, $sizeBytes]);

            $this->pdo->prepare(
                'UPDATE files.v_documents SET current_revision_id = ? WHERE id = ? AND tenant_id = ?'
            )->execute([$revisionId, $documentId, $tenantId]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return ['node_id' => $nodeId, 'document_id' => $documentId, 'revision_id' => $revisionId];
    }
}
