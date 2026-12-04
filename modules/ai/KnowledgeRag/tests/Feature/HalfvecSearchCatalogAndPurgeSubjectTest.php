<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Tests\Feature;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AgentRuntime\Application\Services\ConfirmationGate;
use FlexCrm\Modules\KnowledgeRag\Application\Actions\PurgeSubjectKnowledgeAction;
use FlexCrm\Modules\KnowledgeRag\Application\Actions\PurgeSubjectKnowledgeInput;
use FlexCrm\Modules\KnowledgeRag\Application\Queries\SearchCuratedCatalogsInput;
use FlexCrm\Modules\KnowledgeRag\Application\Queries\SearchCuratedCatalogsQuery;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\HalfvecHnswSearchRepository;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\IngestQueueDispatcher;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HalfvecSearchCatalogAndPurgeSubjectTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string ACTOR_ID = '01950000-0000-7000-8000-000000000003';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000004';
    private const string OP_ID = '01950000-0000-7000-8000-000000000005';
    private const string CONTACT_ID = '01950000-0000-7000-8000-000000000777';

    #[Test]
    public function curatedCatalogSearchRequiresPersonalIndustryAppSeatAndEnforcesBackpressureLimits(): void
    {
        $mounts = [
            [
                'catalog_code' => 'normative_standards_2026',
                'tariff_feature_key' => 'app.normative.enabled',
                'required_app_seat' => 'app:normative',
                'max_disclosure_mode' => 'snippet',
                'state' => 'active',
            ],
        ];

        $catalogQuery = new SearchCuratedCatalogsQuery(
            mountLoader: static fn (): array => $mounts,
            readOnlyCatalogSearcher: static fn (): array => [
                ['chunk_id' => '01HQCAT001', 'snippet' => 'Standard clause 4.2'],
            ],
        );

        // Negative: missing personal AppSeat app:normative -> 403 access.app_seat_required
        $ctxWithoutSeat = $this->makeContext(['plan:base']);
        try {
            $_ = $catalogQuery->execute(new SearchCuratedCatalogsInput('clause 4.2', 5), $ctxWithoutSeat);
            self::fail('Expected 403 access.app_seat_required without personal AppSeat.');
        } catch (DomainProblem $e) {
            self::assertSame('access.app_seat_required', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }

        // Positive: with required AppSeat -> returns CURATED_CATALOG_RO
        $ctxWithSeat = $this->makeContext(['plan:base', 'app:normative']);
        $out = $catalogQuery->execute(new SearchCuratedCatalogsInput('clause 4.2', 5), $ctxWithSeat);
        self::assertCount(1, $out->hits);
        self::assertSame('CURATED_CATALOG_RO', $out->hits[0]['classification']);

        // IngestQueueDispatcher backpressure: < 64KB fast-text, <= 50MB & <= 150p & max 2 concurrent OCR
        $activeOcrSlots = 0;
        $published = [];
        $dispatcher = new IngestQueueDispatcher(
            ocrSlotAcquirer: static function () use (&$activeOcrSlots): ?string {
                if ($activeOcrSlots >= 2) {
                    return null;
                }
                ++$activeOcrSlots;

                return 'slot_'.$activeOcrSlots;
            },
            queuePublisher: static function (string $queue, array $payload) use (&$published): void {
                $published[] = ['queue' => $queue, 'payload' => $payload];
            },
            transactionLevelProbe: static fn (): int => 0,
        );

        $fast = $dispatcher->dispatch(self::ACCOUNT_ID, self::COMPANY_ID, 'doc-1', 'text/plain', 1024, 1);
        self::assertSame(IngestQueueDispatcher::QUEUE_FAST_TEXT, $fast['queue']);
        self::assertSame(3000, $fast['sla_ms']);

        $ocr1 = $dispatcher->dispatch(self::ACCOUNT_ID, self::COMPANY_ID, 'doc-2', 'application/pdf', 1_000_000, 10, true);
        $ocr2 = $dispatcher->dispatch(self::ACCOUNT_ID, self::COMPANY_ID, 'doc-3', 'application/pdf', 52_428_800, 150, true);
        self::assertSame(IngestQueueDispatcher::QUEUE_HEAVY_OCR, $ocr1['queue']);
        self::assertSame(['rus', 'eng'], $ocr2['languages']);

        // 3rd concurrent OCR for same tenant -> 429 backpressure
        try {
            $_ = $dispatcher->dispatch(self::ACCOUNT_ID, self::COMPANY_ID, 'doc-4', 'application/pdf', 100_000, 5, true);
            self::fail('Expected 429 knowledge.ocr_backpressure_exceeded for >2 concurrent OCR.');
        } catch (DomainProblem $e) {
            self::assertSame('knowledge.ocr_backpressure_exceeded', $e->errorCode);
            self::assertSame(429, $e->httpStatus());
        }

        // > 50 MB rejected
        try {
            $_ = $dispatcher->dispatch(self::ACCOUNT_ID, self::COMPANY_ID, 'doc-5', 'application/pdf', 52_428_801, 5, true);
            self::fail('Expected 422 knowledge.ingest_size_exceeded for >50 MB.');
        } catch (DomainProblem $e) {
            self::assertSame('knowledge.ingest_size_exceeded', $e->errorCode);
        }

        // > 150 pages rejected
        try {
            $_ = $dispatcher->dispatch(self::ACCOUNT_ID, self::COMPANY_ID, 'doc-6', 'application/pdf', 100_000, 151, true);
            self::fail('Expected 422 knowledge.ingest_pages_exceeded for >150 pages.');
        } catch (DomainProblem $e) {
            self::assertSame('knowledge.ingest_pages_exceeded', $e->errorCode);
        }
    }

    #[Test]
    public function purgeSubjectRequiresTwoPhaseHitlRejectsDuplicateKeysAndWritesRkn179Journal(): void
    {
        $gates = [];
        $replays = [];
        $journals = [];
        $purgeCalls = 0;

        $action = new PurgeSubjectKnowledgeAction(
            confirmationGateCreator: static function (string $acc, string $cmp, string $actor, string $tool, array $args, string $hash) use (&$gates): array {
                $gateId = '01950000-0000-7000-8000-000000009901';
                $gates[$gateId] = ['hash' => $hash, 'approved' => false];

                return ['gate_id' => $gateId, 'payload_jcs_hash' => $hash];
            },
            confirmationGateVerifier: static function (string $acc, string $cmp, string $gateId, string $ticket) use (&$gates): bool {
                $gate = $gates[$gateId] ?? null;

                return $gate !== null && $gate['approved'] === true && hash_equals($gate['hash'], $ticket);
            },
            replayDeduplicator: static function (string $cmp, string $key) use (&$replays): bool {
                if (isset($replays[$cmp.'|'.$key])) {
                    return false;
                }
                $replays[$cmp.'|'.$key] = true;

                return true;
            },
            subjectPurger: static function (string $acc, string $cmp, string $subjectId, string $reason) use (&$purgeCalls): array {
                ++$purgeCalls;

                return [
                    'purged_bindings' => 2,
                    'purged_knk_chunks' => 14,
                    'purged_agt_rows' => 5,
                    'purged_pii_rows' => 0,
                    'pii_table_present' => false,
                    'destroyed_categories' => ['PERSON', 'EMAIL'],
                ];
            },
            erasureJournalWriter: static function (array $entry) use (&$journals): string {
                $id = '01950000-0000-7000-8000-000000008801';
                $journals[] = ['id' => $id] + $entry;

                return $id;
            },
        );

        // Idempotency key supplied WITHOUT approvalTicket -> MUST NOT bypass HITL (CF-19)
        $ctx = $this->makeContext(['plan:base'], idempotencyKey: 'at1:'.str_repeat('a', 64));
        $phase1 = $action->execute(new PurgeSubjectKnowledgeInput(self::CONTACT_ID), $ctx);

        self::assertSame('awaiting_human_approval', $phase1->status);
        self::assertSame(0, $purgeCalls);
        self::assertNotNull($phase1->gateId);
        self::assertNotNull($phase1->payloadJcsHash);

        // Duplicate JSON keys rejected (S02)
        try {
            $_ = $action->execute(
                new PurgeSubjectKnowledgeInput(
                    subjectContactId: self::CONTACT_ID,
                    rawArgumentsJson: '{"subject_contact_id":"'.self::CONTACT_ID.'","subject_contact_id":"'.self::CONTACT_ID.'"}',
                ),
                $ctx,
            );
            self::fail('Expected 400 on duplicate JSON key.');
        } catch (DomainProblem $e) {
            self::assertSame('knowledge.invalid_json_arguments', $e->errorCode);
            self::assertSame(400, $e->httpStatus());
        }

        // Approve gate & execute Phase 2
        $gates[$phase1->gateId]['approved'] = true;
        $phase2 = $action->execute(
            new PurgeSubjectKnowledgeInput(
                subjectContactId: self::CONTACT_ID,
                approvalTicket: $phase1->payloadJcsHash,
                gateId: $phase1->gateId,
            ),
            $ctx,
        );

        self::assertSame('completed', $phase2->status);
        self::assertSame(14, $phase2->purgedKnkChunksCount);
        self::assertSame(5, $phase2->purgedAgtRowsCount);
        self::assertFalse($phase2->piiMapTablePresent);
        self::assertSame('01950000-0000-7000-8000-000000008801', $phase2->erasureJournalId);
        self::assertCount(1, $journals);
        self::assertSame(19, $journals[0]['destroyed_rows_count']);

        // Replay attempt blocked by S01 atomic deduplicator
        try {
            $_ = $action->execute(
                new PurgeSubjectKnowledgeInput(
                    subjectContactId: self::CONTACT_ID,
                    approvalTicket: $phase1->payloadJcsHash,
                    gateId: $phase1->gateId,
                ),
                $ctx,
            );
            self::fail('Expected 409 knowledge.purge_replay_detected on replay.');
        } catch (DomainProblem $e) {
            self::assertSame('knowledge.purge_replay_detected', $e->errorCode);
            self::assertSame(409, $e->httpStatus());
        }
    }

    #[Test]
    public function verifiesCf21ConsolidationHalfvecSchemaZeroFeedKnowkitAndFailLoudPg19(): void
    {
        $root = dirname(__DIR__, 5);

        // 1. CF-21: single consolidated ai_catalog_mounts, no duplicate 2026_12_01 migration
        self::assertFileDoesNotExist($root.'/apps/ai/database/migrations/2026_12_01_000001_create_ai_catalog_mounts.php');

        $mountsMigration = (string) file_get_contents($root.'/apps/ai/database/migrations/2026_07_06_000002_create_tenant_ai_rag_bindings_and_catalog_mounts.php');
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS ai.ai_catalog_mounts', $mountsMigration);
        self::assertStringContainsString('ai_rag_subject_contacts_gin', $mountsMigration);

        $knkMigration = (string) file_get_contents($root.'/apps/ai/database/migrations/2026_12_12_000100_create_ai_knk_halfvec_and_rag_bindings.php');
        $hnswMigration = (string) file_get_contents($root.'/apps/ai/database/migrations/2026_12_12_000200_create_ai_knk_hnsw_index_concurrently.php');

        self::assertStringContainsString('ext.halfvec(1024)', $knkMigration);
        self::assertStringNotContainsString('vector(1536)', $knkMigration);
        self::assertStringContainsString('withinTransaction = false', $hnswMigration);
        self::assertStringContainsString('CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_knk_chunks_hnsw', $hnswMigration);
        self::assertStringContainsString('halfvec_cosine_ops', $hnswMigration);
        self::assertStringContainsString('m = 16, ef_construction = 128', $hnswMigration);

        // 2. Zero stray knowkit/rag files in apps/feed
        $feedIterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/apps/feed'));
        foreach ($feedIterator as $file) {
            if ($file->isFile()) {
                $lower = strtolower($file->getFilename());
                self::assertStringNotContainsString('knowkit', $lower);
                self::assertDoesNotMatchRegularExpression('/(?:^|[\/_-])rag(?:[_.-]|$)/i', $lower);
            }
        }

        // 3. Manifest checksum consistency
        /** @var array{migrations: list<array<string, mixed>>} $manifest */
        $manifest = json_decode((string) file_get_contents($root.'/architecture/manifests/tenant-migrations.json'), true, flags: JSON_THROW_ON_ERROR);
        $byId = [];
        foreach ($manifest['migrations'] as $entry) {
            $byId[$entry['migration_id']] = $entry;
        }
        foreach ([
            'ai:2026_07_06_000002_create_tenant_ai_rag_bindings_and_catalog_mounts',
            'ai:2026_12_12_000100_create_ai_knk_halfvec_and_rag_bindings',
            'ai:2026_12_12_000200_create_ai_knk_hnsw_index_concurrently',
            'ai:2026_12_12_000300_create_ai_run_delegations_table',
        ] as $id) {
            self::assertArrayHasKey($id, $byId);
            $expectedHash = hash_file('sha256', $root.'/'.$byId[$id]['path']);
            self::assertSame($expectedHash, $byId[$id]['checksum_sha256'], 'Manifest sha256 mismatch for '.$id);
        }

        // 4. Fail-loud PG 19 check when FLEXCRM_TEST_PG_DSN is provided (never markTestSkipped!)
        $dsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (is_string($dsn) && $dsn !== '') {
            $pgUser = getenv('FLEXCRM_TEST_PG_USER');
            $pgPass = getenv('FLEXCRM_TEST_PG_PASS');
            $pdo = new PDO(
                $dsn,
                is_string($pgUser) && $pgUser !== '' ? $pgUser : null,
                is_string($pgPass) && $pgPass !== '' ? $pgPass : null,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            $versionNum = (int) $pdo->query("SELECT current_setting('server_version_num')::int")->fetchColumn();
            self::assertGreaterThanOrEqual(190000, $versionNum);
            $_ = HalfvecHnswSearchRepository::fromPdo($pdo);
        }
    }

    /**
     * @param list<string> $slots
     */
    private function makeContext(array $slots, ?string $idempotencyKey = null): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'scoped',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString(self::ACTOR_ID),
            activeRoleId: UuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.legal',
            licensedAppSlots: $slots,
            policyEpoch: 3,
            operationId: UuidV7::fromString(self::OP_ID),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: 1_005_000_000_000,
            channel: 'mcp',
        );
    }
}
