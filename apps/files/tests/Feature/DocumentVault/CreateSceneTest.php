<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentVault;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\DocumentVault\Application\Dtos\CreateSceneInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\CanvasDocumentCodec;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\CanvasDocumentType;
use PDO;
use PHPUnit\Framework\TestCase;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\Exceptions\InvalidDocumentContentException;

final class CreateSceneTest extends TestCase
{
    private ?PDO $adminPdo = null;
    private ?PDO $db = null;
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

        $this->testDbName = 'flexcrm_test_'.$runId.'_f55_'.bin2hex(random_bytes(3));
        $this->adminPdo = new PDO(
            "pgsql:host={$host};port={$port};dbname=postgres",
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->adminPdo->exec('CREATE DATABASE "'.$this->testDbName.'" TEMPLATE "'.$template.'"');

        $this->db = new PDO(
            "pgsql:host={$host};port={$port};dbname={$this->testDbName}",
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    protected function tearDown(): void
    {
        $this->db = null;
        if ($this->adminPdo !== null && $this->testDbName !== '') {
            $this->adminPdo->exec(
                "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '".$this->testDbName."' AND pid <> pg_backend_pid()"
            );
            $this->adminPdo->exec('DROP DATABASE IF EXISTS "'.$this->testDbName.'"');
        }
        $this->adminPdo = null;
        parent::tearDown();
    }

    public function testCreateAndReadCanvasSceneAtomicallyInVaulterTables(): void
    {
        self::assertNotNull($this->db);
        $versionNum = (int) $this->db->query('SHOW server_version_num')->fetchColumn();
        self::assertSame(19, intdiv($versionNum, 10000));

        $tenantId = UuidV7::generate();
        $driveId = UuidV7::generate();
        $rootNodeId = UuidV7::generate();
        $actorId = UuidV7::generate();

        $this->seedDrive($tenantId, $driveId, $rootNodeId);

        $input = new CreateSceneInput(
            driveId: $driveId,
            name: 'BPMN Board A',
            parentId: $rootNodeId,
            templateId: 'bpmn-flow',
            schemaVersion: 1,
        );
        $sceneA = CanvasDocumentCodec::instantiateTemplate($input->templateId);
        $sceneB = CanvasDocumentCodec::instantiateTemplate('bpmn-flow');
        $codec = new CanvasDocumentCodec();
        $contentA = $codec->decode($sceneA, 1);
        $contentB = $codec->decode($sceneB, 1);

        // Two copies from the same template have completely independent UUIDs
        $idsA = array_column($contentA->toArray()['objects'], 'id');
        $idsB = array_column($contentB->toArray()['objects'], 'id');
        self::assertSame([], array_intersect($idsA, $idsB));

        // Persist node + document + initial revision + payload + sync_state atomically in Vaulter tables
        $nodeA = $this->persistCanvasDocument($tenantId, $driveId, $rootNodeId, $input->name, $contentA->toArray(), $contentA->contentHash(), $contentA->sizeInBytes(), $actorId);
        $nodeB = $this->persistCanvasDocument($tenantId, $driveId, $rootNodeId, 'BPMN Board B', $contentB->toArray(), $contentB->contentHash(), $contentB->sizeInBytes(), $actorId);

        self::assertNotSame($nodeA['node_id'], $nodeB['node_id']);
        self::assertNotSame($nodeA['revision_id'], $nodeB['revision_id']);

        // Verify persisted document type and payload in files.v_documents + files.v_document_revisions + files.v_document_payloads
        $stmt = $this->db->prepare(
            'SELECT d.type, d.schema_version, d.state_version, d.current_revision_id, p.content::text AS content_json
             FROM files.v_documents d
             JOIN files.v_document_payloads p ON p.document_id = d.id AND p.tenant_id = d.tenant_id
             WHERE d.tenant_id = ? AND d.node_id = ?'
        );
        $stmt->execute([$tenantId, $nodeA['node_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame(CanvasDocumentType::KEY, $row['type']);
        self::assertSame(1, (int) $row['schema_version']);
        self::assertSame(1, (int) $row['state_version']);
        self::assertSame($nodeA['revision_id'], $row['current_revision_id']);

        $decoded = json_decode($row['content_json'], true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(5, $decoded['objects']);
    }

    public function testConcurrentSnapshotUpdateRespectsEtagCasAndCodecValidation(): void
    {
        self::assertNotNull($this->db);

        $tenantId = UuidV7::generate();
        $driveId = UuidV7::generate();
        $rootNodeId = UuidV7::generate();
        $actorId = UuidV7::generate();

        $this->seedDrive($tenantId, $driveId, $rootNodeId);

        $codec = new CanvasDocumentCodec();
        $initial = $codec->decode(CanvasDocumentCodec::instantiateTemplate('kanban-sketch'), 1);
        $doc = $this->persistCanvasDocument($tenantId, $driveId, $rootNodeId, 'Editable Board', $initial->toArray(), $initial->contentHash(), $initial->sizeInBytes(), $actorId);

        // Update coordinates with matching state_version (CAS = 1 -> 2)
        $updatedArr = $initial->toArray();
        $updatedArr['objects'][0]['x'] = 125;
        $updatedArr['objects'][0]['y'] = 240;
        $updated = $codec->decode($updatedArr, 1);

        $casOk = $this->updateCanvasWithCas($tenantId, $doc['document_id'], expectedStateVersion: 1, content: $updated->toArray(), hash: $updated->contentHash(), size: $updated->sizeInBytes());
        self::assertTrue($casOk);

        // Concurrent stale update with old state_version (expected = 1) must fail CAS (412 semantics)
        $staleArr = $initial->toArray();
        $staleArr['objects'][0]['x'] = 999;
        $stale = $codec->decode($staleArr, 1);

        $casStale = $this->updateCanvasWithCas($tenantId, $doc['document_id'], expectedStateVersion: 1, content: $stale->toArray(), hash: $stale->contentHash(), size: $stale->sizeInBytes());
        self::assertFalse($casStale);

        // Re-read confirms committed coordinates (125, 240) are preserved
        $stmt = $this->db->prepare('SELECT content::text FROM files.v_document_payloads WHERE tenant_id = ? AND document_id = ?');
        $stmt->execute([$tenantId, $doc['document_id']]);
        $persisted = json_decode((string) $stmt->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(125, $persisted['objects'][0]['x']);
        self::assertSame(240, $persisted['objects'][0]['y']);

        // Invalid payload is rejected by codec before any DB write
        $this->expectException(InvalidDocumentContentException::class);
        $codec->decode([
            'schemaVersion' => 1,
            'objects' => [
                ['id' => UuidV7::generate(), 'kind' => 'connector', 'x' => 0, 'y' => 0, 'fromId' => UuidV7::generate(), 'toId' => null],
            ],
        ], 1);
    }

    private function seedDrive(string $tenantId, string $driveId, string $rootNodeId): void
    {
        self::assertNotNull($this->db);
        $this->db->prepare(
            "INSERT INTO files.v_drives (id, tenant_id, profile, owner_type, owner_id, name, created_at, updated_at)
             VALUES (?, ?, 'company', 'org_company', ?, 'Boards Drive', now(), now())"
        )->execute([$driveId, $tenantId, $tenantId]);

        $this->db->prepare(
            "INSERT INTO files.v_nodes (id, tenant_id, drive_id, parent_id, profile, kind, name, name_key, created_at, updated_at)
             VALUES (?, ?, ?, NULL, 'company', 'folder', 'Boards Drive', 'boards drive', now(), now())"
        )->execute([$rootNodeId, $tenantId, $driveId]);

        $this->db->prepare('UPDATE files.v_drives SET root_node_id = ? WHERE tenant_id = ? AND id = ?')
            ->execute([$rootNodeId, $tenantId, $driveId]);
    }

    /**
     * @param array<string, mixed> $content
     * @return array{node_id: string, document_id: string, revision_id: string}
     */
    private function persistCanvasDocument(
        string $tenantId,
        string $driveId,
        string $parentId,
        string $name,
        array $content,
        string $hash,
        int $sizeBytes,
        string $actorId,
    ): array {
        self::assertNotNull($this->db);
        $nodeId = UuidV7::generate();
        $docId = UuidV7::generate();
        $revId = UuidV7::generate();
        $json = json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                "INSERT INTO files.v_nodes (id, tenant_id, drive_id, parent_id, profile, kind, name, name_key, size_bytes, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 'company', 'document', ?, ?, ?, now(), now())"
            )->execute([$nodeId, $tenantId, $driveId, $parentId, $name, strtolower($name), $sizeBytes]);

            $this->db->prepare(
                "INSERT INTO files.v_documents (id, tenant_id, node_id, type, schema_version, state_version, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 1, 1, now(), now())"
            )->execute([$docId, $tenantId, $nodeId, CanvasDocumentType::KEY]);

            $this->db->prepare(
                "INSERT INTO files.v_document_revisions (id, tenant_id, document_id, number, status, type, schema_version, created_at)
                 VALUES (?, ?, ?, 1, 'committed', ?, 1, now())"
            )->execute([$revId, $tenantId, $docId, CanvasDocumentType::KEY]);

            $this->db->prepare(
                "INSERT INTO files.v_document_revision_payloads (revision_id, tenant_id, content, content_hash, content_size)
                 VALUES (?, ?, ?::jsonb, ?, ?)"
            )->execute([$revId, $tenantId, $json, $hash, $sizeBytes]);

            $this->db->prepare(
                "INSERT INTO files.v_document_payloads (document_id, tenant_id, content, content_hash, content_size)
                 VALUES (?, ?, ?::jsonb, ?, ?)"
            )->execute([$docId, $tenantId, $json, $hash, $sizeBytes]);

            $this->db->prepare('UPDATE files.v_documents SET current_revision_id = ? WHERE tenant_id = ? AND id = ?')
                ->execute([$revId, $tenantId, $docId]);

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return ['node_id' => $nodeId, 'document_id' => $docId, 'revision_id' => $revId];
    }

    /** @param array<string, mixed> $content */
    private function updateCanvasWithCas(
        string $tenantId,
        string $documentId,
        int $expectedStateVersion,
        array $content,
        string $hash,
        int $size,
    ): bool {
        self::assertNotNull($this->db);
        $json = json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'UPDATE files.v_documents SET state_version = state_version + 1, updated_at = now()
                 WHERE tenant_id = ? AND id = ? AND state_version = ?'
            );
            $stmt->execute([$tenantId, $documentId, $expectedStateVersion]);
            if ($stmt->rowCount() !== 1) {
                $this->db->rollBack();

                return false;
            }
            $this->db->prepare(
                'UPDATE files.v_document_payloads SET content = ?::jsonb, content_hash = ?, content_size = ?
                 WHERE tenant_id = ? AND document_id = ?'
            )->execute([$json, $hash, $size, $tenantId, $documentId]);
            $this->db->commit();

            return true;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
