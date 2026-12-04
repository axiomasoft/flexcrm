<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Security\UntrustedContentSanitizer;
use FlexCrm\Modules\KnowledgeRag\Application\Queries\DiscloseEvidenceInput;
use FlexCrm\Modules\KnowledgeRag\Application\Queries\DiscloseEvidenceQuery;
use FlexCrm\Modules\KnowledgeRag\Application\Queries\SearchKnowledgeChunksInput;
use FlexCrm\Modules\KnowledgeRag\Application\Queries\SearchKnowledgeChunksQuery;
use FlexCrm\Modules\KnowledgeRag\Application\Services\GroundedAnswerService;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\HalfvecHnswSearchRepository;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\WireAclBatchEvaluator;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ZeroLagWireAclAndSilentExclusionTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string ACTOR_ID = '01950000-0000-7000-8000-000000000003';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000004';
    private const string OP_ID = '01950000-0000-7000-8000-000000000005';
    private const string FILE_NODE_ALLOWED = '01950000-0000-7000-8000-000000000101';
    private const string FILE_NODE_REVOKED = '01950000-0000-7000-8000-000000000102';
    private const string CRM_ENTITY_ALLOWED = '01950000-0000-7000-8000-000000000201';

    #[Test]
    public function searchFiltersTop40WithFourSetLocalParamsAndZeroLagWireAclBeforeGroundedAnswer(): void
    {
        $capturedSql = '';
        $capturedParams = [];
        $capturedSetLocal = [];
        $wireCalls = [];
        $nowNs = 1_000_000_000_000;
        $txLevel = 0;

        $rows = [
            [
                'chunk_id' => '01HQCHUNKALLOWEDFILE000001',
                'document_id' => '01950000-0000-7000-8000-000000001001',
                'binding_id' => '01950000-0000-7000-8000-000000002001',
                'source_system' => 'vaulter',
                'source_entity_type' => 'file_node',
                'source_entity_id' => self::FILE_NODE_ALLOWED,
                'acl_epoch' => 4,
                'content_text' => '<p>Allowed contract clause</p><script>alert(1)</script>',
            ],
            [
                'chunk_id' => '01HQCHUNKREVOKEDFILE000002',
                'document_id' => '01950000-0000-7000-8000-000000001002',
                'binding_id' => '01950000-0000-7000-8000-000000002002',
                'source_system' => 'vaulter',
                'source_entity_type' => 'file_node',
                'source_entity_id' => self::FILE_NODE_REVOKED,
                'acl_epoch' => 2,
                'content_text' => 'TOP SECRET DENIED TEXT',
            ],
            [
                'chunk_id' => '01HQCHUNKALLOWEDCRM0000003',
                'document_id' => '01950000-0000-7000-8000-000000001003',
                'binding_id' => '01950000-0000-7000-8000-000000002003',
                'source_system' => 'crm',
                'source_entity_type' => 'deal',
                'source_entity_id' => self::CRM_ENTITY_ALLOWED,
                'acl_epoch' => 7,
                'content_text' => 'CRM deal context snippet',
            ],
        ];

        $repo = new HalfvecHnswSearchRepository(
            readTransactionRunner: static function (callable $work) use (&$capturedSetLocal): array {
                $capturedSetLocal = HalfvecHnswSearchRepository::HNSW_SET_LOCAL_STATEMENTS;

                return $work($capturedSetLocal);
            },
            queryExecutor: static function (string $sql, array $params) use (&$capturedSql, &$capturedParams, $rows): array {
                $capturedSql = $sql;
                $capturedParams = $params;

                return $rows;
            },
            currentBindingsLoader: static fn (): array => $rows,
        );

        $acl = new WireAclBatchEvaluator(
            wireRpcInvoker: static function (string $op, string $path, array $payload) use (&$wireCalls): array {
                $wireCalls[] = ['op' => $op, 'path' => $path, 'payload' => $payload];
                if ($op === WireAclBatchEvaluator::FILES_ACL_OPERATION) {
                    return ['allowed_ids' => [self::FILE_NODE_ALLOWED]];
                }

                return [
                    'results' => [
                        ['ref_id' => 'item_0', 'allowed' => true],
                    ],
                ];
            },
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            monotonicClockNs: static function () use (&$nowNs): int {
                return $nowNs;
            },
        );

        $grounded = new GroundedAnswerService(
            new UntrustedContentSanitizer(),
            static fn (string $companyId, string $text): string => $text,
        );

        $query = new SearchKnowledgeChunksQuery(
            repository: $repo,
            aclEvaluator: $acl,
            groundedAnswerService: $grounded,
            queryEmbedder: static fn (): array => array_fill(0, 1024, 0.25),
        );

        $ctx = $this->makeContext($nowNs + 2_000_000_000);
        $output = $query->execute(new SearchKnowledgeChunksInput('contract clause', 10, 'dept_legal'), $ctx);

        self::assertCount(4, $capturedSetLocal);
        self::assertContains("SET LOCAL hnsw.iterative_scan = 'relaxed_order'", $capturedSetLocal);
        self::assertContains('SET LOCAL hnsw.ef_search = 100', $capturedSetLocal);
        self::assertContains('SET LOCAL hnsw.max_scan_tuples = 20000', $capturedSetLocal);
        self::assertContains('SET LOCAL hnsw.scan_mem_multiplier = 2', $capturedSetLocal);

        self::assertStringContainsString('ext.halfvec(1024)', $capturedSql);
        self::assertStringContainsString('OPERATOR(ext.<=>)', $capturedSql);
        self::assertStringContainsString('c.company_id = :company_id', $capturedSql);
        self::assertStringContainsString('c.coarse_partition_key = :coarse_partition_key', $capturedSql);
        self::assertSame(40, $capturedParams['top_limit']);
        self::assertSame('dept_legal', $capturedParams['coarse_partition_key']);

        self::assertCount(2, $wireCalls);
        self::assertSame('files.acl.evaluate_batch', $wireCalls[0]['op']);
        self::assertSame('entities.resolve_access_batch', $wireCalls[1]['op']);

        self::assertCount(2, $output->chunks);
        self::assertSame(1, $output->excludedCount);
        self::assertSame('UNTRUSTED_INTERNAL_TEXT', $output->taintLevel);
        self::assertSame('Allowed contract clause', $output->chunks[0]['snippet']);
        self::assertSame('context_data', $output->groundedBlocks[0]['phase']);
        self::assertStringNotContainsString('TOP SECRET DENIED TEXT', json_encode($output, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function discloseEvidenceSilentlyDropsChunkWhenFileAclRevokedBetweenSearchAndDisclose(): void
    {
        $nowNs = 1_000_000_000_000;
        $fileAllowed = true;

        $chunkId = '01HQCHUNKFILE0000000000001';
        $rows = [
            [
                'chunk_id' => $chunkId,
                'document_id' => '01950000-0000-7000-8000-000000001001',
                'binding_id' => '01950000-0000-7000-8000-000000002001',
                'source_system' => 'vaulter',
                'source_entity_type' => 'file_node',
                'source_entity_id' => self::FILE_NODE_ALLOWED,
                'acl_epoch' => 5,
                'content_text' => 'Confidential tender pricing',
                'is_tombstoned' => false,
            ],
        ];

        $repo = new HalfvecHnswSearchRepository(
            readTransactionRunner: static fn (callable $work): array => $work(HalfvecHnswSearchRepository::HNSW_SET_LOCAL_STATEMENTS),
            queryExecutor: static fn (): array => $rows,
            currentBindingsLoader: static fn (string $acc, string $cmp, array $ids): array => in_array($chunkId, $ids, true) ? $rows : [],
        );

        $acl = new WireAclBatchEvaluator(
            wireRpcInvoker: static function () use (&$fileAllowed): array {
                return ['allowed_ids' => $fileAllowed ? [self::FILE_NODE_ALLOWED] : []];
            },
            transactionLevelProbe: static fn (): int => 0,
            monotonicClockNs: static fn (): int => $nowNs,
        );

        $grounded = new GroundedAnswerService(
            new UntrustedContentSanitizer(),
            static fn (string $companyId, string $text): string => $text,
        );

        $search = new SearchKnowledgeChunksQuery(
            $repo,
            $acl,
            $grounded,
            static fn (): array => array_fill(0, 1024, 0.5),
        );
        $disclose = new DiscloseEvidenceQuery($repo, $acl, $grounded);

        $ctx = $this->makeContext($nowNs + 2_000_000_000);

        // 1. Search succeeds while ACL is active
        $searchOut = $search->execute(new SearchKnowledgeChunksInput('tender pricing', 5), $ctx);
        self::assertCount(1, $searchOut->chunks);

        // 2. Access is revoked in apps/files immediately before disclosure -> 0ms lag silent exclusion
        $fileAllowed = false;
        $discloseRevoked = $disclose->execute(new DiscloseEvidenceInput([$chunkId]), $ctx);
        $discloseMissing = $disclose->execute(new DiscloseEvidenceInput(['01HQNONEXISTENT00000000099']), $ctx);

        self::assertSame(DiscloseEvidenceQuery::EVIDENCE_NOT_FOUND_CODE, $discloseRevoked->status);
        self::assertSame([], $discloseRevoked->disclosed);
        self::assertSame([['chunk_id' => $chunkId, 'code' => 'EVIDENCE_NOT_FOUND']], $discloseRevoked->excluded);

        // Anti-oracle parity: revoked and nonexistent chunks produce identical EVIDENCE_NOT_FOUND shape
        self::assertSame($discloseRevoked->status, $discloseMissing->status);
        self::assertSame('EVIDENCE_NOT_FOUND', $discloseMissing->excluded[0]['code']);
    }

    #[Test]
    public function rejectsActiveTransactionDuringWireAclInsufficientDeadlineAndWrongEmbeddingDimension(): void
    {
        $nowNs = 1_000_000_000_000;
        $txLevel = 1;

        $aclTxActive = new WireAclBatchEvaluator(
            wireRpcInvoker: static fn (): array => [],
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            monotonicClockNs: static fn (): int => $nowNs,
        );

        try {
            $_ = $aclTxActive->evaluate($this->makeContext($nowNs + 1_000_000_000), [[
                'chunk_id' => 'c1',
                'source_system' => 'vaulter',
                'source_entity_id' => self::FILE_NODE_ALLOWED,
            ]]);
            self::fail('Expected S04 DomainProblem when transactionLevel() !== 0.');
        } catch (DomainProblem $e) {
            self::assertSame('knowledge.transaction_active_during_wire_acl', $e->errorCode);
        }

        // S03 deadline < 201ms
        $txLevel = 0;
        try {
            $_ = $aclTxActive->evaluate($this->makeContext($nowNs + 150_000_000), [[
                'chunk_id' => 'c1',
                'source_system' => 'vaulter',
                'source_entity_id' => self::FILE_NODE_ALLOWED,
            ]]);
            self::fail('Expected S03 504 wire.deadline_exceeded when remaining budget < 201ms.');
        } catch (DomainProblem $e) {
            self::assertSame('wire.deadline_exceeded', $e->errorCode);
            self::assertSame(504, $e->httpStatus());
        }

        // Reject vector(1536) dimension (strict halfvec(1024) only)
        try {
            $_ = HalfvecHnswSearchRepository::formatHalfvecLiteral(array_fill(0, 1536, 0.1));
            self::fail('Expected 422 knowledge.invalid_embedding_dimension for 1536-dim vector.');
        } catch (DomainProblem $e) {
            self::assertSame('knowledge.invalid_embedding_dimension', $e->errorCode);
            self::assertSame(422, $e->httpStatus());
        }
    }

    #[Test]
    public function groundedAnswerPreservesMonotonicExternalUntrustedTaintAndReturnsNullWhenEmpty(): void
    {
        $grounded = new GroundedAnswerService(
            new UntrustedContentSanitizer(),
            static fn (string $companyId, string $text): string => $text,
        );

        $empty = $grounded->buildGroundedContext(self::COMPANY_ID, [], [], 5);
        self::assertNull($empty['taint_level']);
        self::assertSame([], $empty['authorized_chunks']);

        $result = $grounded->buildGroundedContext(
            self::COMPANY_ID,
            [
                [
                    'chunk_id' => 'c_ext',
                    'document_id' => 'd1',
                    'binding_id' => 'b1',
                    'source_system' => 'crm',
                    'source_entity_id' => self::CRM_ENTITY_ALLOWED,
                    'acl_epoch' => 1,
                    'content_text' => 'External email body',
                    'taint_level' => GroundedAnswerService::TAINT_EXTERNAL_UNTRUSTED,
                ],
                [
                    'chunk_id' => 'c_int',
                    'document_id' => 'd2',
                    'binding_id' => 'b2',
                    'source_system' => 'vaulter',
                    'source_entity_id' => self::FILE_NODE_ALLOWED,
                    'acl_epoch' => 1,
                    'content_text' => 'Internal file snippet',
                    'taint_level' => GroundedAnswerService::TAINT_INTERNAL_TEXT,
                ],
            ],
            ['c_ext' => true, 'c_int' => true],
            5,
        );

        self::assertSame(GroundedAnswerService::TAINT_EXTERNAL_UNTRUSTED, $result['taint_level']);
        self::assertSame(GroundedAnswerService::TAINT_EXTERNAL_UNTRUSTED, $result['authorized_chunks'][0]['taint_level']);
        self::assertSame(GroundedAnswerService::TAINT_INTERNAL_TEXT, $result['authorized_chunks'][1]['taint_level']);
        self::assertSame(GroundedAnswerService::TAINT_EXTERNAL_UNTRUSTED, $result['grounded_blocks'][0]['taint_level']);
    }

    private function makeContext(int $deadlineNs): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'scoped',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString(self::ACTOR_ID),
            activeRoleId: UuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.legal',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 3,
            operationId: UuidV7::fromString(self::OP_ID),
            idempotencyKey: null,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: $deadlineNs,
            channel: 'mcp',
        );
    }
}
