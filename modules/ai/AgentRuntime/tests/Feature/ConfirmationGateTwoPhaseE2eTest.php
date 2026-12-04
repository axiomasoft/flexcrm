<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Tests\Feature;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AgentRuntime\Application\Actions\CancelAgentRunAction;
use FlexCrm\Modules\AgentRuntime\Application\Actions\CancelAgentRunInput;
use FlexCrm\Modules\AgentRuntime\Application\Services\ConfirmationGate;
use FlexCrm\Modules\AgentRuntime\Application\Services\StrictHitlGateAuthorizer;
use FlexCrm\Modules\AgentRuntime\Infrastructure\ActionJournal;
use FlexCrm\Modules\AgentRuntime\Presentation\ConfirmationApprovalController;
use FlexCrm\Modules\McpHub\Application\Queries\GetConfirmationStatusQuery;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConfirmationGateTwoPhaseE2eTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string REQUESTER_ID = '01950000-0000-7000-8000-000000000011';
    private const string APPROVER_ID = '01950000-0000-7000-8000-000000000022';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000033';

    #[Test]
    public function executesFullTwoPhaseHitlLifecycleFromMcpDryRunThroughRestApprovalAndActionJournal(): void
    {
        $now = 1_760_000_000;
        /** @var array<string, array<string, mixed>> $gates */
        $gates = [];
        /** @var array<string, array<string, mixed>> $locks */
        $locks = [];
        /** @var list<array<string, mixed>> $journalRows */
        $journalRows = [];
        /** @var list<array{cell: string, op: string, headers: array<string, string>}> $dryRunCalls */
        $dryRunCalls = [];
        /** @var list<array{cell: string, op: string, headers: array<string, string>, args: array<string, mixed>}> $wireCommitCalls */
        $wireCommitCalls = [];
        /** @var list<array{cell: string, op: string, args: array<string, mixed>}> $directMcpWireCalls */
        $directMcpWireCalls = [];
        /** @var list<array<string, mixed>> $proxymaCalls */
        $proxymaCalls = [];

        $confirmationGate = ConfirmationGate::forTwoPhase(
            saveGate: static function (array $record) use (&$gates): void {
                $gates[$record['account_id'].'|'.$record['company_id'].'|'.$record['gate_id']] = $record;
            },
            loadGate: static function (string $accountId, string $companyId, string $gateId) use (&$gates): ?array {
                return $gates[$accountId.'|'.$companyId.'|'.$gateId] ?? null;
            },
            updateGate: static function (string $accountId, string $companyId, string $gateId, array $changes) use (&$gates): void {
                $key = $accountId.'|'.$companyId.'|'.$gateId;
                if (isset($gates[$key])) {
                    $gates[$key] = array_merge($gates[$key], $changes);
                }
            },
            acquireIdempotencyLock: static function (string $accountId, string $companyId, string $at1Key, string $gateId, int $ttlSeconds) use (&$locks): bool {
                $key = $accountId.'|'.$companyId.'|'.$at1Key;
                if (isset($locks[$key])) {
                    return false;
                }
                $locks[$key] = ['gate_id' => $gateId, 'ttl' => $ttlSeconds];

                return true;
            },
            releaseIdempotencyLock: static function (string $accountId, string $companyId, string $at1Key) use (&$locks): void {
                unset($locks[$accountId.'|'.$companyId.'|'.$at1Key]);
            },
            clockUnix: static function () use (&$now): int {
                return $now;
            },
        );

        $actionJournal = ActionJournal::forClosures(
            writer: static function (array $row) use (&$journalRows): void {
                $journalRows[] = $row;
            },
            reader: static function (string $accountId, string $companyId, string $gateId) use (&$journalRows): array {
                return array_values(array_filter(
                    $journalRows,
                    static fn (array $r): bool => $r['account_id'] === $accountId
                        && $r['company_id'] === $companyId
                        && $r['gate_id'] === $gateId,
                ));
            },
            lastHashReader: static function (string $accountId, string $companyId) use (&$journalRows): ?string {
                $matching = array_values(array_filter(
                    $journalRows,
                    static fn (array $r): bool => $r['account_id'] === $accountId && $r['company_id'] === $companyId,
                ));

                return $matching === [] ? null : (string) $matching[count($matching) - 1]['entry_hash'];
            },
        );

        $statusQuery = GetConfirmationStatusQuery::fromConfirmationGateStatusReader(
            static fn (string $acc, string $comp, string $gId): ?array => $confirmationGate->getGateStatus($acc, $comp, $gId),
        );

        $registry = $this->makeRegistry();
        $catalog = new DynamicToolsetCatalog($registry);

        $executor = WireOperationMcpExecutor::createStrictWithConfirmationGate(
            catalog: $catalog,
            wireCellInvoker: static function (string $cell, string $op, array $args) use (&$directMcpWireCalls): array {
                $directMcpWireCalls[] = ['cell' => $cell, 'op' => $op, 'args' => $args];

                return ['cell' => $cell, 'op' => $op, 'args' => $args];
            },
            dryRunCellInvoker: static function (string $cell, string $op, array $args, array $headers) use (&$dryRunCalls): array {
                $dryRunCalls[] = ['cell' => $cell, 'op' => $op, 'headers' => $headers];

                return [
                    'entity_id' => 'pay-draft-42',
                    'expected_entity_version' => 5,
                    'diff_preview' => ['amount_minor' => $args['amount_minor'] ?? 0, 'status' => 'draft'],
                ];
            },
            confirmationGateCreator: static function (
                FlexMcpScopeContext $scope,
                string $toolName,
                array $arguments,
                string $at1Key,
                bool $taintEscalated,
                int $ttlSeconds,
                ?array $dryRunData,
                array $descriptor,
            ) use ($confirmationGate): array {
                $_ = $at1Key;
                $policy = is_array($descriptor['confirmation_policy'] ?? null) ? $descriptor['confirmation_policy'] : [];
                /** @var list<string> $perms */
                $perms = is_array($descriptor['required_permissions'] ?? null) ? array_values($descriptor['required_permissions']) : [];
                /** @var array<string, mixed> $diff */
                $diff = is_array($dryRunData['diff_preview'] ?? null) ? $dryRunData['diff_preview'] : [];

                return $confirmationGate->createGate(
                    accountId: $scope->accountId,
                    companyId: $scope->companyId,
                    requesterActorId: $scope->actorId,
                    requesterRoleId: $scope->activeRoleId,
                    toolName: $toolName,
                    operationId: (string) $descriptor['operation_id'],
                    ownerCell: (string) $descriptor['owner_cell'],
                    args: $arguments,
                    hostScopeHash: $scope->hostScopeHash,
                    requiredTariffSlot: (string) $descriptor['required_tariff_slot'],
                    requiredTariffFeature: is_string($descriptor['required_tariff_feature'] ?? null) ? $descriptor['required_tariff_feature'] : null,
                    requiredAppSeat: is_string($descriptor['required_app_seat'] ?? null) ? $descriptor['required_app_seat'] : null,
                    requiredPermissions: $perms,
                    epochsAtCreate: [
                        'pol' => $scope->policyEpoch,
                        'rev' => $scope->revocationEpoch,
                        'rol' => $scope->roleEpoch,
                        'seat' => $scope->appSeatEpoch,
                    ],
                    entityId: is_string($dryRunData['entity_id'] ?? null) ? $dryRunData['entity_id'] : null,
                    expectedEntityVersion: is_int($dryRunData['expected_entity_version'] ?? null) ? $dryRunData['expected_entity_version'] : null,
                    diffPreview: $diff,
                    confirmationMode: (string) ($policy['mode'] ?? 'always_two_phase'),
                    fourEyesRequired: (bool) ($policy['four_eyes_required'] ?? true),
                    taintEscalated: $taintEscalated,
                    ttlSeconds: $ttlSeconds,
                );
            },
            confirmationStatusQuery: $statusQuery,
            confirmationGateVerifier: static function (
                FlexMcpScopeContext $scope,
                string $toolName,
                array $rawArguments,
                string $approvalTicket,
            ) use (&$gates, $confirmationGate): bool {
                foreach ($gates as $gate) {
                    if (($gate['account_id'] ?? null) === $scope->accountId
                        && ($gate['company_id'] ?? null) === $scope->companyId
                        && is_string($gate['payload_jcs_hash'] ?? null)
                        && hash_equals($gate['payload_jcs_hash'], $approvalTicket)
                    ) {
                        if ($confirmationGate->verifyApprovedTicket(
                            accountId: $scope->accountId,
                            companyId: $scope->companyId,
                            gateId: (string) $gate['gate_id'],
                            toolName: $toolName,
                            rawArguments: $rawArguments,
                            submittedAt1Key: $approvalTicket,
                        )) {
                            return true;
                        }
                    }
                }

                return false;
            },
            transactionLevelProbe: static fn (): int => 0,
            proxymaAifinaInvoker: static function (array $envelope) use (&$proxymaCalls): array {
                $proxymaCalls[] = $envelope;

                return ['structuredContent' => ['payment_draft_id' => 'pay-draft-42', 'status' => 'created']];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:hitl_e2e',
            liveAifinaSchemaProvider: static function (string $toolName) use ($registry): ?array {
                $descriptor = $registry->v2Descriptor($toolName);
                if ($descriptor === null) {
                    return null;
                }
                /** @var array<string, mixed> $inputSchema */
                $inputSchema = is_array($descriptor['input_schema'] ?? null) ? $descriptor['input_schema'] : [];

                return [
                    'name' => (string) $descriptor['name'],
                    'description' => (string) $descriptor['description'],
                    'inputSchema' => $inputSchema,
                ];
            },
            proxymaHmacSecret: 'test-e2e-proxyma-hmac-secret',
        );

        // Phase 1: Untrusted taint triggers taintEscalated=true + Wire Dry-Run + ConfirmationGate::createGate()
        $requesterScope = $this->makeScope(actorId: self::REQUESTER_ID, taintLevel: 'UNTRUSTED_EXTERNAL');
        $originalArgs = [
            'counterparty_ref' => 'cp-42',
            'amount_minor' => 250_000,
            'vat_rate' => 'VAT_20',
            'purpose' => "\fInvoice 42\f",
            'due_date' => '2026-12-20',
        ];
        $phase1 = $executor->execute(
            scope: $requesterScope,
            toolName: 'aifina_create_payment_draft',
            rawArguments: $originalArgs,
            deadlineMonotonicNs: 10_000_000_000,
            nowMonotonicNs: 1_000_000_000,
        );

        self::assertSame('input_required', $phase1['resultType']);
        /** @var array<string, mixed> $inputRequired */
        $inputRequired = $phase1['inputRequired'];
        self::assertSame('elicitation/create', $inputRequired['method']);
        self::assertTrue($inputRequired['taint_escalated']);
        self::assertSame(5, $inputRequired['expected_entity_version']);
        self::assertCount(1, $dryRunCalls);
        self::assertSame('true', $dryRunCalls[0]['headers']['FlexCrm-Dry-Run']);

        $gateId = (string) $inputRequired['gate_id'];
        $payloadJcsHash = (string) $inputRequired['payload_jcs_hash'];
        self::assertMatchesRegularExpression('/\Aat1:[0-9a-f]{64}\z/', $payloadJcsHash);

        // Query status via mcp_confirmation_status -> delegates to GetConfirmationStatusQuery -> pending
        $pendingStatus = $executor->execute(
            scope: $requesterScope,
            toolName: 'mcp_confirmation_status',
            rawArguments: ['gate_id' => $gateId],
            deadlineMonotonicNs: 10_000_000_000,
            nowMonotonicNs: 1_000_000_000,
        );
        /** @var array<string, mixed> $pendingStructured */
        $pendingStructured = $pendingStatus['structuredContent'];
        self::assertSame('pending', $pendingStructured['status']);
        self::assertSame(300, $pendingStructured['remaining_ttl_seconds']);

        // Phase 2: REST POST /v1/confirmations/{gateId}/approve via ConfirmationApprovalController
        $authorizer = new StrictHitlGateAuthorizer(
            confirmationGate: $confirmationGate,
            liveApproverContextResolver: static fn (): array => [
                'account_tariff_status' => 'active',
                'account_tariff_slots' => ['plan:base', 'app:accounting'],
                'account_tariff_features' => ['ai.mcp.enabled', 'aifina.core.enabled'],
                'approver_app_seats' => ['app:accounting'],
                'approver_role_capabilities' => ['aifina.payment.create'],
                'epochs' => ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1],
            ],
            wireCommitInvoker: static function (string $cell, string $op, array $args, array $headers) use (&$wireCommitCalls): array {
                $wireCommitCalls[] = ['cell' => $cell, 'op' => $op, 'headers' => $headers, 'args' => $args];

                return ['committed' => true, 'payment_draft_id' => 'pay-draft-42'];
            },
            actionJournalAppender: static function (array $entry) use ($actionJournal): string {
                return $actionJournal->append($entry)['id'];
            },
            clockUnix: static function () use (&$now): int {
                return $now;
            },
            transactionLevelProbe: static fn (): int => 0,
        );

        $controller = new ConfirmationApprovalController(
            authorizer: $authorizer,
            approverAuthenticator: static fn (): array => [
                'account_id' => self::ACCOUNT_ID,
                'company_id' => self::COMPANY_ID,
                'approver_actor_id' => self::APPROVER_ID,
                'approver_active_role_id' => self::ROLE_ID,
            ],
        );

        // S02 duplicate JSON key rejected with 400
        $dupResp = $controller->handleApproveRaw(
            gateId: $gateId,
            headers: [],
            rawBody: '{"submitted_payload_jcs_hash":"'.$payloadJcsHash.'","submitted_payload_jcs_hash":"'.$payloadJcsHash.'"}',
            startedMonotonicNs: 1_000_000_000,
        );
        self::assertSame(400, $dupResp->getStatusCode());

        // S11 boundary field override rejected with 422
        $boundaryResp = $controller->handleApproveRaw(
            gateId: $gateId,
            headers: [],
            rawBody: json_encode([
                'submitted_payload_jcs_hash' => $payloadJcsHash,
                'company_id' => '01950000-0000-7000-8000-000000009999',
            ], JSON_THROW_ON_ERROR),
            startedMonotonicNs: 1_000_000_000,
        );
        self::assertSame(422, $boundaryResp->getStatusCode());

        // Unacknowledged taint rejected with 422 ai.taint_acknowledgement_required
        $noAckResp = $controller->handleApproveRaw(
            gateId: $gateId,
            headers: [],
            rawBody: json_encode([
                'submitted_payload_jcs_hash' => $payloadJcsHash,
                'explicit_taint_ack' => false,
            ], JSON_THROW_ON_ERROR),
            startedMonotonicNs: 1_000_000_000,
        );
        self::assertSame(422, $noAckResp->getStatusCode());
        /** @var array<string, mixed> $noAckBody */
        $noAckBody = json_decode((string) $noAckResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('ai.taint_acknowledgement_required', $noAckBody['error_code']);

        // Valid approve with explicit_taint_ack=true succeeds with 200 OK
        $okResp = $controller->handleApproveRaw(
            gateId: $gateId,
            headers: [],
            rawBody: json_encode([
                'submitted_payload_jcs_hash' => $payloadJcsHash,
                'explicit_taint_ack' => true,
            ], JSON_THROW_ON_ERROR),
            startedMonotonicNs: 1_000_000_000,
        );
        self::assertSame(200, $okResp->getStatusCode());
        /** @var array<string, mixed> $okBody */
        $okBody = json_decode((string) $okResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('approved', $okBody['status']);
        self::assertSame($payloadJcsHash, $okBody['idempotency_key']);
        self::assertCount(1, $wireCommitCalls);
        self::assertSame($payloadJcsHash, $wireCommitCalls[0]['headers']['FlexCrm-Idempotency-Key']);
        self::assertSame('5', $wireCommitCalls[0]['headers']['FlexCrm-Expected-Entity-Version']);

        // Status query now reflects 'approved' + outcome
        $approvedStatus = $executor->execute(
            scope: $requesterScope,
            toolName: 'mcp_confirmation_status',
            rawArguments: ['gate_id' => $gateId],
            deadlineMonotonicNs: 10_000_000_000,
            nowMonotonicNs: 1_000_000_000,
        );
        /** @var array<string, mixed> $approvedStructured */
        $approvedStructured = $approvedStatus['structuredContent'];
        self::assertSame('approved', $approvedStructured['status']);

        // Negative test: replaying an approved at1: ticket with tampered rawArguments MUST fail closed (403 ai.confirmation_gate_invalid)
        $tamperedArgs = $originalArgs;
        $tamperedArgs['amount_minor'] = 999_999_999;
        try {
            $_ = $executor->execute(
                scope: $requesterScope,
                toolName: 'aifina_create_payment_draft',
                rawArguments: $tamperedArgs,
                deadlineMonotonicNs: 10_000_000_000,
                nowMonotonicNs: 1_000_000_000,
                approvalTicket: $payloadJcsHash,
                explicitTaintAck: true,
            );
            self::fail('Expected replaying approved at1: ticket with modified rawArguments to fail with 403 ai.confirmation_gate_invalid.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('ai.confirmation_gate_invalid', $problem->errorCode);
        }
        self::assertCount(0, $directMcpWireCalls);
        self::assertCount(0, $proxymaCalls);

        // Positive replay with the exact approved payload succeeds via ConfirmationGate::verifyApprovedTicket
        $replayedResult = $executor->execute(
            scope: $requesterScope,
            toolName: 'aifina_create_payment_draft',
            rawArguments: $originalArgs,
            deadlineMonotonicNs: 10_000_000_000,
            nowMonotonicNs: 1_000_000_000,
            approvalTicket: $payloadJcsHash,
            explicitTaintAck: true,
        );
        self::assertSame('complete', $replayedResult['resultType']);
        self::assertCount(1, $proxymaCalls);
        self::assertSame($payloadJcsHash, $proxymaCalls[0]['approval_ticket']);

        // Reject endpoint test on a second pending gate
        $secondArgs = [
            'counterparty_ref' => 'cp-88',
            'amount_minor' => 10_000,
            'vat_rate' => 'VAT_20',
            'purpose' => 'Second draft',
            'due_date' => '2026-12-21',
        ];
        $phase1Second = $executor->execute(
            scope: $requesterScope,
            toolName: 'aifina_create_payment_draft',
            rawArguments: $secondArgs,
            deadlineMonotonicNs: 10_000_000_000,
            nowMonotonicNs: 1_000_000_000,
        );
        /** @var array<string, mixed> $secondInputRequired */
        $secondInputRequired = $phase1Second['inputRequired'];
        $secondGateId = (string) $secondInputRequired['gate_id'];
        $secondPayloadHash = (string) $secondInputRequired['payload_jcs_hash'];
        $rejectResp = $controller->handleRejectRaw(
            gateId: $secondGateId,
            headers: [],
            rawBody: '{"reason":"wrong_counterparty"}',
        );
        self::assertSame(200, $rejectResp->getStatusCode());
        /** @var array<string, mixed> $rejectBody */
        $rejectBody = json_decode((string) $rejectResp->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('rejected', $rejectBody['status']);

        // Replaying rejected gate's ticket MUST also fail closed with 403 ai.confirmation_gate_invalid
        try {
            $_ = $executor->execute(
                scope: $requesterScope,
                toolName: 'aifina_create_payment_draft',
                rawArguments: $secondArgs,
                deadlineMonotonicNs: 10_000_000_000,
                nowMonotonicNs: 1_000_000_000,
                approvalTicket: $secondPayloadHash,
                explicitTaintAck: true,
            );
            self::fail('Expected rejected gate ticket to fail closed with 403 ai.confirmation_gate_invalid.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('ai.confirmation_gate_invalid', $problem->errorCode);
        }
    }

    #[Test]
    public function cancelAgentRunActionNeverConflatesOperationIdempotencyKeyWithConfirmationApprovalTicket(): void
    {
        $killSwitchCalls = 0;
        $cancelCalls = 0;
        $verifiedCalls = 0;

        $action = new CancelAgentRunAction(
            confirmationGateCreator: static fn (string $acc, string $comp, string $actor, string $tool, array $args, string $hash): array => [
                'gate_id' => '01950000-0000-7000-8000-000000000888',
                'payload_jcs_hash' => $hash,
            ],
            confirmationGateVerifier: static function (string $acc, string $comp, string $gateId, string $ticket) use (&$verifiedCalls): bool {
                ++$verifiedCalls;

                return $gateId === '01950000-0000-7000-8000-000000000888' && str_starts_with($ticket, 'at1:');
            },
            killSwitchActivator: static function () use (&$killSwitchCalls): void {
                ++$killSwitchCalls;
            },
            runCanceller: static function () use (&$cancelCalls): void {
                ++$cancelCalls;
            },
        );

        // OperationContext has idempotencyKey set, yet approvalTicket is null -> MUST create gate, NOT cancel!
        $ctx = new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_ID),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: SdkUuidV7::fromString(self::REQUESTER_ID),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString('01950000-0000-7000-8000-000000000777'),
            idempotencyKey: 'idemp-http-key-not-approval-ticket',
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: 10_000_000_000,
            channel: 'mcp',
        );

        $phase1 = $action->execute(new CancelAgentRunInput('run-500', 'operator_stop'), $ctx);
        self::assertSame('awaiting_human_approval', $phase1->status);
        self::assertFalse($phase1->killSwitchActivated);
        self::assertSame(0, $killSwitchCalls);
        self::assertSame(0, $cancelCalls);

        // Phase 2 with verified gate_id + matching at1: approvalTicket activates kill-switch and cancels run
        $phase2 = $action->execute(
            new CancelAgentRunInput(
                runId: 'run-500',
                reason: 'operator_stop',
                approvalTicket: $phase1->payloadJcsHash,
                gateId: $phase1->gateId,
            ),
            $ctx,
        );
        self::assertSame('cancelled', $phase2->status);
        self::assertTrue($phase2->killSwitchActivated);
        self::assertSame(1, $verifiedCalls);
        self::assertSame(1, $killSwitchCalls);
        self::assertSame(1, $cancelCalls);
    }

    #[Test]
    public function supportsFailLoudPg19VerificationWhenTestDsnIsProvided(): void
    {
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

        // Always verify both E10.2 PG 19 migrations declare RlsPolicyBuilder + InitPlan + ai_gateway roles + flexcrm.* GUC
        $root = dirname(__DIR__, 5);
        $aiAgtMigration = (string) file_get_contents($root.'/apps/ai/database/migrations/2026_12_10_000100_create_ai_agt_schema_and_tables.php');
        $guardsMigration = (string) file_get_contents($root.'/apps/ai/database/migrations/2026_12_10_000200_create_ai_llm_dispatch_guards_table.php');

        self::assertStringContainsString('CREATE SCHEMA IF NOT EXISTS ai_agt AUTHORIZATION ai_gateway_owner', $aiAgtMigration);
        self::assertStringContainsString("current_setting('flexcrm.active_company_id', true)", $aiAgtMigration);
        self::assertStringContainsString("->appendOnlyWorm()", $aiAgtMigration);
        self::assertStringContainsString('ai_gateway_runtime', $aiAgtMigration);
        self::assertStringContainsString('ai_gateway_worker', $aiAgtMigration);

        self::assertStringContainsString('ai.ai_llm_dispatch_guards', $guardsMigration);
        self::assertStringContainsString("('guarded', 'released', 'captured')", $guardsMigration);
        self::assertStringContainsString('ai_llm_dispatch_guards_company_dispatch_uidx', $guardsMigration);
        self::assertStringContainsString("current_setting('flexcrm.active_company_id', true)", $guardsMigration);
    }

    private function makeRegistry(): CanonicalToolRegistry
    {
        $jcs = new class(new JcsCanonicalizer()) implements CanonicalJson {
            public function __construct(private readonly JcsCanonicalizer $inner) {}

            public function canonicalize(string $json, bool $zeroFloat = false): string
            {
                return $this->inner->canonicalize($json, $zeroFloat);
            }
        };

        $registry = new CanonicalToolRegistry(new ToolSchemaValidator(), $jcs);
        $registry->registerCanonicalAiAndAifinaTools();

        return $registry;
    }

    private function makeScope(string $actorId, string $taintLevel = 'TRUSTED_ACTOR'): FlexMcpScopeContext
    {
        $hash = FlexMcpScopeContext::computeHostScopeHash(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            actorId: $actorId,
            activeRoleId: self::ROLE_ID,
            userAppSeats: ['app:accounting'],
            tariffSnapshotId: 'snap_e2e_v2',
            policyEpoch: 1,
            roleEpoch: 1,
            appSeatEpoch: 1,
        );

        return new FlexMcpScopeContext(
            accountId: self::ACCOUNT_ID,
            tenantDbName: 'acc_0195000000007000',
            companyId: self::COMPANY_ID,
            actorId: $actorId,
            activeRoleId: self::ROLE_ID,
            accountTariffSlots: ['plan:base', 'app:accounting'],
            accountTariffFeatures: ['ai.mcp.enabled', 'aifina.core.enabled'],
            userAppSeats: ['app:accounting'],
            activeRoleCapabilities: ['ai.mcp.discover', 'aifina.payment.create'],
            agentAllowlist: null,
            revocationEpoch: 1,
            policyEpoch: 1,
            roleEpoch: 1,
            appSeatEpoch: 1,
            tariffSnapshotId: 'snap_e2e_v2',
            hostScopeHash: $hash,
            authTransport: 'ed25519_assertion',
            runTaintLevel: $taintLevel,
        );
    }
}
