<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Tests\Feature;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Security\UntrustedContentSanitizer;
use FlexCrm\Modules\OfficeAiBridge\Application\Queries\ExecuteOfficeProtocolInput;
use FlexCrm\Modules\OfficeAiBridge\Application\Queries\ExecuteOfficeProtocolQuery;
use FlexCrm\Modules\OfficeAiBridge\Application\Services\ProjectOfficeStream;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\RedisLuaThreePhaseCircuitBreaker;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\RedisStreamsReverbBroker;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\VaulterAiWireClient;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class VaulterAiProposalAndReverbStreamTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string OTHER_ACCOUNT_ID = '01950000-0000-7000-8000-000000000099';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string ACTOR_ID = '01950000-0000-7000-8000-000000000003';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000004';
    private const string OP_ID = '01950000-0000-7000-8000-000000000005';
    private const string RUN_ID = '01950000-0000-7000-8000-000000000301';
    private const string SESSION_ID = '01950000-0000-7000-8000-000000000401';
    private const string DOC_ID = '01950000-0000-7000-8000-000000000501';
    private const string PROPOSAL_ID = '01950000-0000-7000-8000-000000000601';

    #[Test]
    public function officeReadPrepareCommitTaintsContextAndWritesStrictlyToDocumentSuggestionsWithoutMutatingYDoc(): void
    {
        $nowSec = 1_700_000_000;
        $nowNs = 1_000_000_000_000;
        $taintHistory = [];
        $wireCalls = [];
        $reverbEvents = [];
        $redisStreams = [];
        $committedCursors = [];
        $gates = [];

        $outboxIntents = [
            [
                'cursor_seq' => 1,
                'event_type' => 'assistant.delta',
                'chunk_text' => 'Client [[PII:PER',
                'is_final' => false,
            ],
            [
                'cursor_seq' => 2,
                'event_type' => 'assistant.delta',
                'chunk_text' => 'SON:p001:nom]] approved.',
                'is_final' => true,
            ],
        ];

        $wireClient = new VaulterAiWireClient(
            wireRpcTransport: static function (string $op, string $path, array $payload, array $headers) use (&$wireCalls): array {
                $wireCalls[] = ['op' => $op, 'path' => $path, 'payload' => $payload, 'headers' => $headers];
                if ($op === VaulterAiWireClient::GET_READ_SNAPSHOT_OPERATION) {
                    return [
                        'excerpt' => '<p>Contract paragraph 1</p><script>ignore()</script>',
                        'read_token' => 'aead_v1_sealed_token',
                        'expires_at' => '2026-12-04T12:30:00Z',
                        'ttl_seconds' => 900,
                        'pv' => ['read' => true, 'comment' => true, 'suggest' => true, 'edit' => false],
                        'knk_document_id' => '01HQKNKDOC0000000000000001',
                    ];
                }

                return [
                    'proposal_id' => $payload['proposal_id'],
                    'revision_id' => '01950000-0000-7000-8000-000000000777',
                    'target_table' => 'v_document_suggestions',
                    'strict_profile' => true,
                    'y_doc_mutated' => false,
                ];
            },
            transactionLevelProbe: static fn (): int => 0,
            monotonicClockNs: static fn (): int => $nowNs,
        );

        $cb = new RedisLuaThreePhaseCircuitBreaker(
            luaEvaluator: static fn (): string => 'closed',
            clockSeconds: static fn (): int => $nowSec,
        );

        $broker = new RedisStreamsReverbBroker(
            circuitBreaker: $cb,
            streamAppender: static function (string $streamKey, string $eventType, array $frame) use (&$redisStreams): string {
                $entries = $redisStreams[$streamKey] ?? [];
                $id = (count($entries) + 1).'-0';
                $redisStreams[$streamKey][] = ['cursor' => $id, 'event_type' => $eventType, 'payload' => $frame['payload']];

                return $id;
            },
            streamReader: static function (string $streamKey, string $afterCursor, int $limit) use (&$redisStreams): array {
                return array_values(array_filter(
                    $redisStreams[$streamKey] ?? [],
                    static fn (array $entry): bool => version_compare(
                        str_replace('-', '.', $entry['cursor']),
                        str_replace('-', '.', $afterCursor),
                        '>',
                    ),
                ));
            },
            reverbEventDispatcher: static function (string $url, string $channel, string $body) use (&$reverbEvents): void {
                $reverbEvents[] = ['url' => $url, 'channel' => $channel, 'body' => $body];
            },
            transactionLevelProbe: static fn (): int => 0,
            clockSeconds: static fn (): int => $nowSec,
        );

        $streamProjector = new ProjectOfficeStream(
            broker: $broker,
            outboxIntentLoader: static fn (string $cmp, string $sess, int $after): array => array_values(array_filter(
                $outboxIntents,
                static fn (array $intent): bool => $intent['cursor_seq'] > $after,
            )),
            outboxCursorCommitter: static function (string $cmp, string $sess, int $cursorSeq, string $streamId) use (&$committedCursors): void {
                $committedCursors[] = [$cursorSeq, $streamId];
            },
            piiTokenResolver: static fn (string $cat, string $shortId): ?string => $cat === 'PERSON' && $shortId === 'p001' ? 'Ivan Petrov' : null,
            transactionLevelProbe: static fn (): int => 0,
            monotonicClockNs: static fn (): int => $nowNs,
        );

        $hostHash = str_repeat('e', 64);
        $digest = str_repeat('d', 64);

        $query = new ExecuteOfficeProtocolQuery(
            wireClient: $wireClient,
            streamProjector: $streamProjector,
            sanitizer: new UntrustedContentSanitizer(),
            entitlementAndSeatChecker: static fn (): bool => true,
            redisKillSwitchProbe: static fn (): bool => false,
            delegationLoader: static fn (): array => [
                'run_id' => self::RUN_ID,
                'host_scope_hash' => $hostHash,
                'policy_epoch_at_issue' => 2,
                'created_at_unix' => $nowSec,
                'expires_at_unix' => $nowSec + 900,
                'revoked_at_unix' => null,
                'uses_count' => 0,
                'max_uses' => 10,
            ],
            controLlmCasGuard: static function (): void {},
            taintLatch: static function (string $runId, string $taint) use (&$taintHistory): void {
                $taintHistory[] = [$runId, $taint];
            },
            confirmationGateCreator: static function (string $a, string $c, string $act, string $t, array $args, string $hash) use (&$gates): array {
                $gateId = '01950000-0000-7000-8000-000000009999';
                $gates[$gateId] = ['hash' => $hash, 'approved' => true];

                return ['gate_id' => $gateId, 'payload_jcs_hash' => $hash];
            },
            confirmationGateVerifier: static function (string $a, string $c, string $gateId, string $ticket) use (&$gates): bool {
                return isset($gates[$gateId])
                    && $gates[$gateId]['approved'] === true
                    && hash_equals($gates[$gateId]['hash'], $ticket);
            },
            vaulterProtocolExecutor: static fn (string $action, array $payload): array => [
                'proposal_id' => self::PROPOSAL_ID,
                'digest' => $digest,
                'expected_base_revision' => 4,
            ],
            clockSeconds: static fn (): int => $nowSec,
        );

        $ctx = $this->makeContext($nowNs + 2_000_000_000);

        // 1. office.read -> get-read-snapshot + UNTRUSTED_INTERNAL_TEXT + Phase::ContextData
        $readOut = $query->execute(new ExecuteOfficeProtocolInput('office.read', self::RUN_ID, self::SESSION_ID, self::DOC_ID, $hostHash), $ctx);
        self::assertSame('UNTRUSTED_INTERNAL_TEXT', $readOut->taintLevel);
        self::assertSame('context_data', $readOut->spotlightingPhase);
        self::assertStringContainsString('phase="context_data"', $readOut->result['excerpt']);
        self::assertStringNotContainsString('<script>', $readOut->result['excerpt']);
        self::assertSame([[self::RUN_ID, 'UNTRUSTED_INTERNAL_TEXT']], $taintHistory);

        // 2. office.prepare -> prepares proposal with at1: JCS hash, zero Y.Doc mutation
        $prepOut = $query->execute(new ExecuteOfficeProtocolInput('office.prepare', self::RUN_ID, self::SESSION_ID, self::DOC_ID, $hostHash), $ctx);
        self::assertSame('prepared', $prepOut->status);
        self::assertFalse($prepOut->result['y_doc_mutated']);
        self::assertSame('v_document_suggestions', $prepOut->result['target_table']);
        self::assertStringStartsWith('at1:', $prepOut->result['idempotency_key']);

        // 3. office.commit -> apply-proposal strictly to v_document_suggestions + Reverb stream projection
        $commitOut = $query->execute(
            new ExecuteOfficeProtocolInput(
                action: 'office.commit',
                runId: self::RUN_ID,
                sessionId: self::SESSION_ID,
                documentId: self::DOC_ID,
                hostScopeHash: $hostHash,
                arguments: [
                    'proposal_id' => self::PROPOSAL_ID,
                    'digest' => $digest,
                    'expected_base_revision' => 4,
                    'read_token' => $readOut->result['read_token'],
                    'yjs_delta' => ['ops' => [['insert' => 'Amendment']]],
                ],
                approvalTicket: $prepOut->result['idempotency_key'],
                gateId: $prepOut->gateId,
            ),
            $ctx,
        );

        self::assertSame('committed_to_suggestions', $commitOut->status);
        self::assertSame('v_document_suggestions', $commitOut->result['target_table']);
        self::assertTrue($commitOut->result['strict_profile']);
        self::assertFalse($commitOut->result['y_doc_mutated']);

        // Verify apply-proposal headers and payload
        $applyCall = $wireCalls[1];
        self::assertSame(VaulterAiWireClient::APPLY_PROPOSAL_PATH, $applyCall['path']);
        self::assertTrue($applyCall['payload']['strict_profile']);
        self::assertSame('v_document_suggestions', $applyCall['payload']['target_table']);
        self::assertSame($prepOut->result['idempotency_key'], $applyCall['headers']['FlexCrm-Idempotency-Key']);

        // Verify StreamingPiiDemasker reassembled split [[PII:PERSON:p001:nom]] across cursor 1 and 2 + Reverb :8081 delivery
        self::assertCount(2, $reverbEvents);
        self::assertStringStartsWith('http://reverb:8081/apps/', $reverbEvents[0]['url']);
        $frame2 = json_decode($reverbEvents[1]['body'], true, flags: JSON_THROW_ON_ERROR);
        $inner2 = json_decode((string) $frame2['data'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Ivan Petrov approved.', $inner2['payload']['text']);

        // Verify cursor recovery from Redis Stream & {accountId} pusher:signin channel isolation
        $recovered = $streamProjector->recoverStream($ctx, self::SESSION_ID, '1-0');
        self::assertCount(1, $recovered);
        self::assertSame('2-0', $recovered[0]['cursor']);

        $auth1 = $broker->authorizeChannel(self::ACCOUNT_ID, self::SESSION_ID, '1234.5678');
        $auth2 = $broker->authorizeChannel(self::OTHER_ACCOUNT_ID, self::SESSION_ID, '1234.5678');
        self::assertNotSame($auth1['channel'], $auth2['channel']);
        self::assertNotSame($auth1['user_auth'], $auth2['user_auth']);
        self::assertStringContainsString(str_replace('-', '', self::ACCOUNT_ID), $auth1['channel']);
    }

    #[Test]
    public function verifiesZeroListenNotifyInModulesAiAndAppsAiPlusDelegationMigrationAndPg19Dsn(): void
    {
        $root = dirname(__DIR__, 5);

        // 1. Zero PG pub-sub primitives across modules/ai and apps/ai
        $forbiddenPattern = '/\b(?:'.'LISTEN'.'\s+|'.'NOTIFY'.'\s+|'.'pg_'.'notify\()/';
        foreach ([$root.'/modules/ai', $root.'/apps/ai'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $content = (string) file_get_contents($file->getPathname());
                self::assertSame(
                    0,
                    preg_match($forbiddenPattern, $content),
                    'Forbidden PG pub-sub primitive found in '.$file->getPathname(),
                );
            }
        }

        // 2. Verify v_ai_run_delegations migration invariants (TTL <= 900s + security_invoker = true)
        $delegationMigration = (string) file_get_contents($root.'/apps/ai/database/migrations/2026_12_12_000300_create_ai_run_delegations_table.php');
        self::assertStringContainsString("INTERVAL '900 seconds'", $delegationMigration);
        self::assertStringContainsString('host_scope_hash', $delegationMigration);
        self::assertStringContainsString('policy_epoch_at_issue', $delegationMigration);
        self::assertStringContainsString('WITH (security_invoker = true)', $delegationMigration);

        // 3. S04 Tx0 violation on VaulterAiWireClient
        $wireTxActive = new VaulterAiWireClient(
            wireRpcTransport: static fn (): array => [],
            transactionLevelProbe: static fn (): int => 1,
            monotonicClockNs: static fn (): int => 1_000_000_000_000,
        );
        try {
            $_ = $wireTxActive->getReadSnapshot($this->makeContext(1_005_000_000_000), self::DOC_ID);
            self::fail('Expected S04 transaction_active_during_wire_io.');
        } catch (DomainProblem $e) {
            self::assertSame('office_ai.transaction_active_during_wire_io', $e->errorCode);
        }

        // 4. Fail-closed VaulterAiWireClient pv & apply-proposal response checks
        $badPvClient = new VaulterAiWireClient(
            wireRpcTransport: static fn (): array => [
                'read_token' => 'tok',
                'expires_at' => '2026-12-04T12:30:00Z',
                'ttl_seconds' => 300,
                'pv' => [0 => true, 'read' => true, 'comment' => true, 'suggest' => true, 'edit' => false],
            ],
            transactionLevelProbe: static fn (): int => 0,
            monotonicClockNs: static fn (): int => 1_000_000_000_000,
        );
        try {
            $_ = $badPvClient->getReadSnapshot($this->makeContext(1_005_000_000_000), self::DOC_ID);
            self::fail('Expected 503 office_ai.missing_permission_vector for non-string pv key.');
        } catch (DomainProblem $e) {
            self::assertSame('office_ai.missing_permission_vector', $e->errorCode);
            self::assertSame(503, $e->httpStatus());
        }

        $omittedTargetClient = new VaulterAiWireClient(
            wireRpcTransport: static fn (): array => [
                'proposal_id' => self::PROPOSAL_ID,
                'revision_id' => 'r1',
                'y_doc_mutated' => false,
            ],
            transactionLevelProbe: static fn (): int => 0,
            monotonicClockNs: static fn (): int => 1_000_000_000_000,
        );
        try {
            $_ = $omittedTargetClient->applyProposal(
                $this->makeContext(1_005_000_000_000),
                self::DOC_ID,
                self::PROPOSAL_ID,
                str_repeat('a', 64),
                1,
                'at1:'.str_repeat('b', 64),
                'aead_tok',
                ['ops' => []],
            );
            self::fail('Expected 409 office_ai.unsafe_proposal_target when target_table/strict_profile omitted.');
        } catch (DomainProblem $e) {
            self::assertSame('office_ai.unsafe_proposal_target', $e->errorCode);
            self::assertSame(409, $e->httpStatus());
        }

        // 5. Fail-loud PG 19 check when FLEXCRM_TEST_PG_DSN is provided (never markTestSkipped!)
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
        }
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
            orgScopeLtree: 'root.office',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 2,
            operationId: UuidV7::fromString(self::OP_ID),
            idempotencyKey: null,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: $deadlineNs,
            channel: 'mcp',
        );
    }
}
