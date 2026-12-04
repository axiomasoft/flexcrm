<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Domain\TransactionBoundaryViolationException;
use FlexCrm\Sdk\Attributes\Operation;
use PDO;
use Throwable;

/**
 * Isolation bridge for `agentools/platform-chatom` AST blocks (`agentools.ai-citation`,
 * `artifact-ref`, `action-ref`):
 * 1. Persists structured AST blocks strictly inside `ai_agt` tables (`0` direct SQL in `messenger.*`).
 * 2. Blocks Markdown external image exfiltration (`![...](https://...)`) inside AST payloads.
 * 3. Delivers structured blocks to `apps/messenger` strictly via signed Wire RPC
 *    `POST /internal/v1/messenger/messages/append-structured-blocks` (`FlexCrm-*` headers, `Tx0`, `>= 201ms`).
 */
final readonly class ChatomWireBridgeAdapter
{
    public const int MIN_WIRE_DEADLINE_MS = Operation::MIN_TIMEOUT_MS; // 201ms

    public const string MESSENGER_APPEND_BLOCKS_ENDPOINT = '/internal/v1/messenger/messages/append-structured-blocks';

    /** @var list<string> */
    public const array ALLOWED_BLOCK_TYPES = [
        'agentools.ai-citation',
        'artifact-ref',
        'action-ref',
        'agentools.artifact-ref',
        'agentools.action-ref',
    ];

    private const string MARKDOWN_IMAGE_EXFIL_PATTERN = '/!\[[^\]]*\]\(\s*https?:\/\//i';

    /**
     * @param Closure(string, string, string, string, string, list<array<string, mixed>>): list<string> $aiAgtBlockPersister
     *        `(string $accountId, string $companyId, string $runId, string $threadId, string $messageId, array $blocks): list<string>`
     * @param Closure(string, array<string, mixed>, array<string, string>, int): array<string, mixed> $messengerWireClient
     *        `(string $endpoint, array $payload, array $wireHeaders, int $timeoutMs): array`
     * @param Closure(): int $transactionLevelProbe
     */
    public function __construct(
        private Closure $aiAgtBlockPersister,
        private Closure $messengerWireClient,
        private Closure $transactionLevelProbe,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    /**
     * Real PostgreSQL 19 persister targeting strictly `ai_agt.chatom_ast_*` tables (`0` SQL in `messenger.*`).
     *
     * @return Closure(string, string, string, string, string, list<array<string, mixed>>): list<string>
     */
    #[\NoDiscard]
    public static function pdoAiAgtPersister(PDO $pdo): Closure
    {
        return static function (
            string $accountId,
            string $companyId,
            string $runId,
            string $threadId,
            string $messageId,
            array $blocks,
        ) use ($pdo): array {
            $startedTx = false;
            if (! $pdo->inTransaction()) {
                $pdo->beginTransaction();
                $startedTx = true;
            }

            try {
                $gucStmt = $pdo->prepare(<<<'SQL'
                    SELECT
                        pg_catalog.set_config('flexcrm.account_id', :account_id, true),
                        pg_catalog.set_config('flexcrm.active_company_id', :company_id, true)
                    SQL);
                $gucStmt->execute([
                    ':account_id' => $accountId,
                    ':company_id' => $companyId,
                ]);
                $gucStmt->closeCursor();

                $persistedIds = [];

                foreach ($blocks as $block) {
                    $id = UuidV7::generate();
                    $blockType = (string) ($block['type'] ?? '');
                    $instanceId = (string) ($block['instance_id'] ?? $id);
                    $dataJson = json_encode($block['data'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                    if ($blockType === 'agentools.ai-citation') {
                        $stmt = $pdo->prepare(<<<'SQL'
                            INSERT INTO ai_agt.chatom_ast_citations (
                                id, account_id, company_id, run_id, thread_id, message_id,
                                instance_id, block_type, source_ref, source_revision
                            ) VALUES (
                                :id, :account_id, :company_id, :run_id, :thread_id, :message_id,
                                :instance_id, :block_type, :source_ref::jsonb, :source_revision
                            )
                            SQL);
                        $stmt->execute([
                            ':id' => $id,
                            ':account_id' => $accountId,
                            ':company_id' => $companyId,
                            ':run_id' => $runId,
                            ':thread_id' => $threadId,
                            ':message_id' => $messageId,
                            ':instance_id' => $instanceId,
                            ':block_type' => $blockType,
                            ':source_ref' => $dataJson,
                            ':source_revision' => is_int($block['source_revision'] ?? null) ? $block['source_revision'] : 1,
                        ]);
                    } elseif ($blockType === 'artifact-ref' || $blockType === 'agentools.artifact-ref') {
                        $stmt = $pdo->prepare(<<<'SQL'
                            INSERT INTO ai_agt.chatom_ast_artifact_refs (
                                id, account_id, company_id, run_id, thread_id, message_id,
                                instance_id, block_type, artifact_ref
                            ) VALUES (
                                :id, :account_id, :company_id, :run_id, :thread_id, :message_id,
                                :instance_id, :block_type, :artifact_ref::jsonb
                            )
                            SQL);
                        $stmt->execute([
                            ':id' => $id,
                            ':account_id' => $accountId,
                            ':company_id' => $companyId,
                            ':run_id' => $runId,
                            ':thread_id' => $threadId,
                            ':message_id' => $messageId,
                            ':instance_id' => $instanceId,
                            ':block_type' => $blockType,
                            ':artifact_ref' => $dataJson,
                        ]);
                    } else {
                        $stmt = $pdo->prepare(<<<'SQL'
                            INSERT INTO ai_agt.chatom_ast_action_refs (
                                id, account_id, company_id, run_id, thread_id, message_id,
                                instance_id, block_type, action_ref, wire_delivery_status
                            ) VALUES (
                                :id, :account_id, :company_id, :run_id, :thread_id, :message_id,
                                :instance_id, :block_type, :action_ref::jsonb, 'pending'
                            )
                            SQL);
                        $stmt->execute([
                            ':id' => $id,
                            ':account_id' => $accountId,
                            ':company_id' => $companyId,
                            ':run_id' => $runId,
                            ':thread_id' => $threadId,
                            ':message_id' => $messageId,
                            ':instance_id' => $instanceId,
                            ':block_type' => $blockType,
                            ':action_ref' => $dataJson,
                        ]);
                    }

                    $persistedIds[] = $id;
                }

                if ($startedTx) {
                    $pdo->commit();
                }

                return $persistedIds;
            } catch (Throwable $exception) {
                if ($startedTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                throw $exception;
            }
        };
    }

    /**
     * Persists AST blocks in `ai_agt` and delivers them to `apps/messenger` strictly over Wire RPC.
     *
     * @param array<string, mixed> $scope
     * @param list<array<string, mixed>> $blocks
     * @return array{
     *   persisted_block_ids: list<string>,
     *   wire_endpoint: string,
     *   wire_idempotency_key: string,
     *   delivered_count: int,
     *   wire_response: array<string, mixed>
     * }
     */
    #[\NoDiscard]
    public function persistAndDeliverBlocks(
        array $scope,
        string $runId,
        string $threadId,
        string $messageId,
        array $blocks,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): array {
        $txLevel = ($this->transactionLevelProbe)();
        if ($txLevel !== 0) {
            throw new TransactionBoundaryViolationException('tenant', $txLevel);
        }

        if ($blocks === []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.chatom_blocks_empty',
                detail: 'At least one structured AST block is required for ChatomWireBridgeAdapter.',
                httpStatusOverride: 422,
            );
        }

        $remainingMs = $this->assertDeadlineBudget($deadlineMonotonicNs, $nowMonotonicNs);

        $normalizedBlocks = [];
        foreach ($blocks as $block) {
            $type = $block['type'] ?? null;
            if (! is_string($type) || ! in_array($type, self::ALLOWED_BLOCK_TYPES, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'ai.chatom_block_type_forbidden',
                    detail: sprintf('Unsupported AgenTools Chatom AST block type "%s".', is_string($type) ? $type : get_debug_type($type)),
                    httpStatusOverride: 422,
                );
            }

            $this->assertNoMarkdownImageExfiltration($block);
            $normalizedBlocks[] = $block;
        }

        $accountId = (string) ($scope['account_id'] ?? '');
        $companyId = (string) ($scope['company_id'] ?? '');

        // 1. Persist strictly into local `ai_agt` tables (0 direct SQL in `messenger.*`)
        $persistedIds = ($this->aiAgtBlockPersister)(
            $accountId,
            $companyId,
            $runId,
            $threadId,
            $messageId,
            $normalizedBlocks,
        );

        // Re-assert Tx0 after local ai_agt persistence before Wire network call (`S04`)
        $txLevelAfterPersist = ($this->transactionLevelProbe)();
        if ($txLevelAfterPersist !== 0) {
            throw new TransactionBoundaryViolationException('tenant', $txLevelAfterPersist);
        }

        // 2. Deliver structured AST blocks strictly via signed Wire RPC to `apps/messenger`
        $idempotencyKey = 'chatom:'.hash('sha256', $this->jcs->canonicalizeValue([
            'account_id' => $accountId,
            'company_id' => $companyId,
            'run_id' => $runId,
            'thread_id' => $threadId,
            'message_id' => $messageId,
            'blocks' => $normalizedBlocks,
        ], zeroFloat: true));

        $wireHeaders = [
            'FlexCrm-Account-Id' => $accountId,
            'FlexCrm-Company-Id' => $companyId,
            'FlexCrm-Actor-Id' => (string) ($scope['actor_id'] ?? ''),
            'FlexCrm-Active-Role-Id' => (string) ($scope['active_role_id'] ?? ''),
            'FlexCrm-Host-Scope-Hash' => (string) ($scope['host_scope_hash'] ?? ''),
            'FlexCrm-Caller-Cell' => 'ai',
            'FlexCrm-Idempotency-Key' => $idempotencyKey,
            'FlexCrm-Deadline-Remaining-Ms' => (string) $remainingMs,
        ];

        $wirePayload = [
            'run_id' => $runId,
            'thread_id' => $threadId,
            'message_id' => $messageId,
            'blocks' => $normalizedBlocks,
        ];

        $wireResponse = ($this->messengerWireClient)(
            self::MESSENGER_APPEND_BLOCKS_ENDPOINT,
            $wirePayload,
            $wireHeaders,
            $remainingMs,
        );

        return [
            'persisted_block_ids' => $persistedIds,
            'wire_endpoint' => self::MESSENGER_APPEND_BLOCKS_ENDPOINT,
            'wire_idempotency_key' => $idempotencyKey,
            'delivered_count' => count($normalizedBlocks),
            'wire_response' => $wireResponse,
        ];
    }

    private function assertDeadlineBudget(int $deadlineMonotonicNs, int $nowMonotonicNs): int
    {
        $remainingNs = $deadlineMonotonicNs - $nowMonotonicNs;
        $remainingMs = $remainingNs <= 0 ? 0 : intdiv($remainingNs, 1_000_000);
        if ($remainingMs < self::MIN_WIRE_DEADLINE_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf(
                    'Monotonic WireDeadlineBudget (%dms) is below minimum %dms for ChatomWireBridgeAdapter (S03).',
                    $remainingMs,
                    self::MIN_WIRE_DEADLINE_MS,
                ),
                httpStatusOverride: 504,
            );
        }

        return $remainingMs;
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private function assertNoMarkdownImageExfiltration(array $node): void
    {
        foreach ($node as $value) {
            if (is_string($value) && preg_match(self::MARKDOWN_IMAGE_EXFIL_PATTERN, $value) === 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'ai.markdown_exfiltration_blocked',
                    detail: 'External Markdown image URLs inside AgenTools Chatom AST blocks are strictly forbidden.',
                    httpStatusOverride: 422,
                );
            }
            if (is_array($value)) {
                $this->assertNoMarkdownImageExfiltration($value);
            }
        }
    }
}
