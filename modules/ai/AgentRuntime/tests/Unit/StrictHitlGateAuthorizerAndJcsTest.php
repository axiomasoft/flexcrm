<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Application\Services\ConfirmationGate;
use FlexCrm\Modules\AgentRuntime\Application\Services\StrictHitlGateAuthorizer;
use FlexCrm\Modules\AgentRuntime\Infrastructure\ActionJournal;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StrictHitlGateAuthorizerAndJcsTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string REQUESTER_ID = '01950000-0000-7000-8000-000000000010';
    private const string APPROVER_ID = '01950000-0000-7000-8000-000000000020';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000030';
    private const string HOST_SCOPE_HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    #[Test]
    public function preservesFormFeedUnderPhp86SafeTrimWhenComputingAt1JcsHashAndRejectsDuplicateJsonKeys(): void
    {
        self::assertSame("\fvalue\f", ConfirmationGate::trimSafe(" \t\n\r\v\fvalue\f \n\r\t\v"));

        $hashFormFeed = ConfirmationGate::computePayloadJcsHash(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            tool: 'sales_update_deal',
            args: ['note' => "\fvalue\f", 'amount_minor' => 150_000],
            entityId: 'deal-42',
            expectedVersion: 7,
        );
        $hashFormFeedWithSpaces = ConfirmationGate::computePayloadJcsHash(
            accountId: ' '.self::ACCOUNT_ID."\n",
            companyId: self::COMPANY_ID,
            tool: 'sales_update_deal',
            args: ['amount_minor' => 150_000, 'note' => " \t\fvalue\f \n"],
            entityId: 'deal-42',
            expectedVersion: 7,
        );
        $hashWithoutFormFeed = ConfirmationGate::computePayloadJcsHash(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            tool: 'sales_update_deal',
            args: ['note' => 'value', 'amount_minor' => 150_000],
            entityId: 'deal-42',
            expectedVersion: 7,
        );

        self::assertMatchesRegularExpression('/\Aat1:[0-9a-f]{64}\z/', $hashFormFeed);
        self::assertSame($hashFormFeed, $hashFormFeedWithSpaces);
        self::assertNotSame($hashFormFeed, $hashWithoutFormFeed);

        // S02: Duplicate JSON keys rejected BEFORE canonicalization
        try {
            $_ = ConfirmationGate::computePayloadJcsHash(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                tool: 'sales_update_deal',
                args: ['note' => 'safe'],
                rawArgsJson: '{"note":"first","note":"second"}',
            );
            self::fail('Expected duplicate JSON key to be rejected with 400 ai.duplicate_json_key.');
        } catch (DomainProblem $problem) {
            self::assertSame(400, $problem->httpStatus());
            self::assertSame('ai.duplicate_json_key', $problem->errorCode);
        }

        // Zero-float enforcement in JCS payload
        try {
            $_ = ConfirmationGate::computePayloadJcsHash(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                tool: 'sales_update_deal',
                args: ['price' => 12.34],
            );
            self::fail('Expected float argument to be rejected by RFC 8785 zero-float canonicalizer.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('ai.confirmation_payload_invalid', $problem->errorCode);
        }
    }

    #[Test]
    public function rejectsApprovalWhenTtlExceeds300sOrExpiredWithoutCallingWireCommit(): void
    {
        $now = 1_760_000_000;
        $wireCommitCalls = 0;
        $harness = $this->createHarness($now, $wireCommitCalls);

        // Creating gate with TTL > 300s fails closed immediately
        try {
            $_ = $harness['gate']->createGate(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                requesterActorId: self::REQUESTER_ID,
                requesterRoleId: self::ROLE_ID,
                toolName: 'aifina_create_payment_draft',
                operationId: 'aifina.payments.create_draft',
                ownerCell: 'federated',
                args: ['amount_minor' => 50_000],
                hostScopeHash: self::HOST_SCOPE_HASH,
                requiredTariffSlot: 'app:accounting',
                requiredTariffFeature: 'aifina.core.enabled',
                requiredAppSeat: 'app:accounting',
                requiredPermissions: ['aifina.payment.create'],
                epochsAtCreate: ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1],
                ttlSeconds: 301,
            );
            self::fail('Expected TTL > 300s to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('ai.confirmation_ttl_invalid', $problem->errorCode);
        }

        // Valid 300s gate, then clock advances past TTL (+301s)
        $created = $harness['gate']->createGate(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            requesterActorId: self::REQUESTER_ID,
            requesterRoleId: self::ROLE_ID,
            toolName: 'aifina_create_payment_draft',
            operationId: 'aifina.payments.create_draft',
            ownerCell: 'federated',
            args: ['amount_minor' => 50_000],
            hostScopeHash: self::HOST_SCOPE_HASH,
            requiredTariffSlot: 'app:accounting',
            requiredTariffFeature: 'aifina.core.enabled',
            requiredAppSeat: 'app:accounting',
            requiredPermissions: ['aifina.payment.create'],
            epochsAtCreate: ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1],
            ttlSeconds: 300,
        );

        $now += 301;

        try {
            $_ = $harness['authorizer']->authorizeAndCommit(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                gateId: (string) $created['gate_id'],
                approverActorId: self::APPROVER_ID,
                approverActiveRoleId: self::ROLE_ID,
                submittedPayloadJcsHash: (string) $created['payload_jcs_hash'],
                explicitTaintWarningAcknowledged: false,
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected expired ConfirmationGate to fail closed with 409.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('ai.confirmation_gate_expired', $problem->errorCode);
        }

        self::assertSame(0, $wireCommitCalls);
    }

    #[Test]
    public function rejectsApprovalWhenApproverLacksPersonalAppSeatOrViolatesFourEyesSoDOrEpochDrifts(): void
    {
        $now = 1_760_000_000;
        $wireCommitCalls = 0;
        $liveSeats = [];
        $liveEpochs = ['pol' => 3, 'rev' => 1, 'rol' => 2, 'seat' => 4];
        $harness = $this->createHarness($now, $wireCommitCalls, $liveSeats, $liveEpochs);

        $created = $harness['gate']->createGate(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            requesterActorId: self::REQUESTER_ID,
            requesterRoleId: self::ROLE_ID,
            toolName: 'aifina_post_primary_document',
            operationId: 'aifina.ledger.post_primary_document',
            ownerCell: 'federated',
            args: ['document_ref' => 'doc-77', 'amount_minor' => 200_000],
            hostScopeHash: self::HOST_SCOPE_HASH,
            requiredTariffSlot: 'app:accounting',
            requiredTariffFeature: 'aifina.core.enabled',
            requiredAppSeat: 'app:accounting',
            requiredPermissions: ['aifina.document.post'],
            epochsAtCreate: ['pol' => 3, 'rev' => 1, 'rol' => 2, 'seat' => 4],
            entityId: 'doc-77',
            expectedEntityVersion: 4,
            confirmationMode: 'always_two_phase',
            fourEyesRequired: true,
            ttlSeconds: 300,
        );

        // 1. Approver lacks personal AppSeat (D2) -> 403 access.app_seat_required
        try {
            $_ = $harness['authorizer']->authorizeAndCommit(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                gateId: (string) $created['gate_id'],
                approverActorId: self::APPROVER_ID,
                approverActiveRoleId: self::ROLE_ID,
                submittedPayloadJcsHash: (string) $created['payload_jcs_hash'],
                explicitTaintWarningAcknowledged: false,
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected missing personal AppSeat on approver to fail with 403 access.app_seat_required.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.app_seat_required', $problem->errorCode);
        }

        // 2. Grant personal AppSeat, but requester tries to self-approve under always_two_phase (4-eyes SoD)
        $liveSeats = ['app:accounting'];
        try {
            $_ = $harness['authorizer']->authorizeAndCommit(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                gateId: (string) $created['gate_id'],
                approverActorId: self::REQUESTER_ID,
                approverActiveRoleId: self::ROLE_ID,
                submittedPayloadJcsHash: (string) $created['payload_jcs_hash'],
                explicitTaintWarningAcknowledged: false,
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected self-approval under always_two_phase to fail SoD check.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('ai.sod_four_eyes_violation', $problem->errorCode);
        }

        // 3. Increment Redis app_seat_epoch -> gate invalidated with 409 ai.confirmation_scope_epoch_drift
        $liveEpochs['seat'] = 5;
        try {
            $_ = $harness['authorizer']->authorizeAndCommit(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                gateId: (string) $created['gate_id'],
                approverActorId: self::APPROVER_ID,
                approverActiveRoleId: self::ROLE_ID,
                submittedPayloadJcsHash: (string) $created['payload_jcs_hash'],
                explicitTaintWarningAcknowledged: false,
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Redis epoch drift to invalidate ConfirmationGate.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('ai.confirmation_scope_epoch_drift', $problem->errorCode);
        }

        self::assertSame(0, $wireCommitCalls);
    }

    #[Test]
    public function blocksTaintEscalatedGateWithoutExplicitAcknowledgementAndCommitsWithAckToActionJournal(): void
    {
        $now = 1_760_000_000;
        $wireCommitCalls = 0;
        $liveSeats = ['app:accounting'];
        $liveEpochs = ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];
        $harness = $this->createHarness($now, $wireCommitCalls, $liveSeats, $liveEpochs);

        $created = $harness['gate']->createGate(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            requesterActorId: self::REQUESTER_ID,
            requesterRoleId: self::ROLE_ID,
            toolName: 'aifina_create_payment_draft',
            operationId: 'aifina.payments.create_draft',
            ownerCell: 'federated',
            args: ['counterparty_ref' => 'cp-42', 'amount_minor' => 95_000],
            hostScopeHash: self::HOST_SCOPE_HASH,
            requiredTariffSlot: 'app:accounting',
            requiredTariffFeature: 'aifina.core.enabled',
            requiredAppSeat: 'app:accounting',
            requiredPermissions: ['aifina.payment.create'],
            epochsAtCreate: ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1],
            entityId: 'cp-42',
            expectedEntityVersion: 3,
            confirmationMode: 'always_two_phase',
            fourEyesRequired: true,
            taintEscalated: true,
            ttlSeconds: 300,
        );

        // Missing explicitTaintWarningAcknowledged -> 422 ai.taint_acknowledgement_required
        try {
            $_ = $harness['authorizer']->authorizeAndCommit(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                gateId: (string) $created['gate_id'],
                approverActorId: self::APPROVER_ID,
                approverActiveRoleId: self::ROLE_ID,
                submittedPayloadJcsHash: (string) $created['payload_jcs_hash'],
                explicitTaintWarningAcknowledged: false,
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected 422 ai.taint_acknowledgement_required without explicit taint ack.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('ai.taint_acknowledgement_required', $problem->errorCode);
        }
        self::assertSame(0, $wireCommitCalls);

        // With explicitTaintWarningAcknowledged === true -> commits, locks at1: for 86400s, writes ActionJournal
        $approved = $harness['authorizer']->authorizeAndCommit(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            gateId: (string) $created['gate_id'],
            approverActorId: self::APPROVER_ID,
            approverActiveRoleId: self::ROLE_ID,
            submittedPayloadJcsHash: (string) $created['payload_jcs_hash'],
            explicitTaintWarningAcknowledged: true,
            deadlineMonotonicNs: 5_000_000_000,
            nowMonotonicNs: 1_000_000_000,
        );

        self::assertSame('approved', $approved['status']);
        self::assertSame(86_400, $approved['idempotency_ttl_seconds']);
        self::assertSame(1, $wireCommitCalls);

        $journalEntries = $harness['journal']->listByGate(self::ACCOUNT_ID, self::COMPANY_ID, (string) $created['gate_id']);
        self::assertCount(1, $journalEntries);
        self::assertSame('approved', $journalEntries[0]['decision']);
        self::assertTrue((bool) $journalEntries[0]['taint_escalated']);
        self::assertTrue((bool) $journalEntries[0]['explicit_taint_ack']);
    }

    #[Test]
    public function releasesAt1IdempotencyKeyStrictlyOn409CrmOccVersionDriftAndRequiresGateRecreation(): void
    {
        $now = 1_760_000_000;
        $wireCommitCalls = 0;
        $liveSeats = ['app:accounting'];
        $liveEpochs = ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];
        $forceOccDrift = true;
        $harness = $this->createHarness($now, $wireCommitCalls, $liveSeats, $liveEpochs, $forceOccDrift);

        $gate1 = $harness['gate']->createGate(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            requesterActorId: self::REQUESTER_ID,
            requesterRoleId: self::ROLE_ID,
            toolName: 'aifina_create_payment_draft',
            operationId: 'aifina.payments.create_draft',
            ownerCell: 'crm',
            args: ['counterparty_ref' => 'cp-42', 'amount_minor' => 100_000],
            hostScopeHash: self::HOST_SCOPE_HASH,
            requiredTariffSlot: 'app:accounting',
            requiredTariffFeature: 'aifina.core.enabled',
            requiredAppSeat: 'app:accounting',
            requiredPermissions: ['aifina.payment.create'],
            epochsAtCreate: ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1],
            entityId: 'deal-99',
            expectedEntityVersion: 1,
            confirmationMode: 'always_two_phase',
            ttlSeconds: 300,
        );

        try {
            $_ = $harness['authorizer']->authorizeAndCommit(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                gateId: (string) $gate1['gate_id'],
                approverActorId: self::APPROVER_ID,
                approverActiveRoleId: self::ROLE_ID,
                submittedPayloadJcsHash: (string) $gate1['payload_jcs_hash'],
                explicitTaintWarningAcknowledged: false,
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected 409 crm.occ_version_drift on version mismatch.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('crm.occ_version_drift', $problem->errorCode);
            self::assertTrue((bool) ($problem->context['idempotency_key_released'] ?? false));
            self::assertTrue((bool) ($problem->context['recreate_required'] ?? false));
        }

        // Old gate cannot be retried directly — must be recreated
        $status1 = $harness['gate']->getGateStatus(self::ACCOUNT_ID, self::COMPANY_ID, (string) $gate1['gate_id']);
        self::assertNotNull($status1);
        self::assertSame('version_drift_recreate_required', $status1['status']);

        // Lock was released ONLY for crm.occ_version_drift, so a freshly created gate can acquire & commit
        $forceOccDrift = false;
        $gate2 = $harness['gate']->createGate(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            requesterActorId: self::REQUESTER_ID,
            requesterRoleId: self::ROLE_ID,
            toolName: 'aifina_create_payment_draft',
            operationId: 'aifina.payments.create_draft',
            ownerCell: 'crm',
            args: ['counterparty_ref' => 'cp-42', 'amount_minor' => 100_000],
            hostScopeHash: self::HOST_SCOPE_HASH,
            requiredTariffSlot: 'app:accounting',
            requiredTariffFeature: 'aifina.core.enabled',
            requiredAppSeat: 'app:accounting',
            requiredPermissions: ['aifina.payment.create'],
            epochsAtCreate: ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1],
            entityId: 'deal-99',
            expectedEntityVersion: 1,
            confirmationMode: 'always_two_phase',
            ttlSeconds: 300,
        );

        $approved = $harness['authorizer']->authorizeAndCommit(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            gateId: (string) $gate2['gate_id'],
            approverActorId: self::APPROVER_ID,
            approverActiveRoleId: self::ROLE_ID,
            submittedPayloadJcsHash: (string) $gate2['payload_jcs_hash'],
            explicitTaintWarningAcknowledged: false,
            deadlineMonotonicNs: 5_000_000_000,
            nowMonotonicNs: 1_000_000_000,
        );
        self::assertSame('approved', $approved['status']);
        self::assertSame(2, $wireCommitCalls);

        // Attempting to release lock for a non-OCC reason fails closed (S01/S05)
        try {
            $harness['gate']->releaseIdempotencyLock(
                self::ACCOUNT_ID,
                self::COMPANY_ID,
                (string) $gate2['payload_jcs_hash'],
                (string) $gate2['gate_id'],
                'transient_timeout',
            );
            self::fail('Expected lock release outside crm.occ_version_drift to be forbidden.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('ai.confirmation_lock_release_forbidden', $problem->errorCode);
        }
    }

    #[Test]
    public function enforcesTtlWildcardsEpochsAndRequesterOrApproverGrantsOnReject(): void
    {
        $now = 1_760_000_000;
        $wireCommitCalls = 0;
        $liveSeats = [];
        $liveEpochs = ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];
        $harness = $this->createHarness($now, $wireCommitCalls, $liveSeats, $liveEpochs);

        // 1. Expired gate cannot be rejected; it transitions to 'expired' with 409 ai.confirmation_gate_expired
        $expiredGate = $harness['gate']->createGate(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            requesterActorId: self::REQUESTER_ID,
            requesterRoleId: self::ROLE_ID,
            toolName: 'aifina_create_payment_draft',
            operationId: 'aifina.payments.create_draft',
            ownerCell: 'federated',
            args: ['amount_minor' => 10_000],
            hostScopeHash: self::HOST_SCOPE_HASH,
            requiredTariffSlot: 'app:accounting',
            requiredTariffFeature: 'aifina.core.enabled',
            requiredAppSeat: 'app:accounting',
            requiredPermissions: ['aifina.payment.create'],
            epochsAtCreate: ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1],
            ttlSeconds: 60,
        );
        $now += 61;
        try {
            $_ = $harness['authorizer']->reject(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                gateId: (string) $expiredGate['gate_id'],
                approverActorId: self::REQUESTER_ID,
                approverActiveRoleId: self::ROLE_ID,
            );
            self::fail('Expected expired gate reject to fail closed with 409 ai.confirmation_gate_expired.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('ai.confirmation_gate_expired', $problem->errorCode);
        }
        $expiredStatus = $harness['gate']->getGateStatus(self::ACCOUNT_ID, self::COMPANY_ID, (string) $expiredGate['gate_id']);
        self::assertSame('expired', $expiredStatus['status'] ?? null);
        self::assertCount(0, $harness['journal']->listByGate(self::ACCOUNT_ID, self::COMPANY_ID, (string) $expiredGate['gate_id']));

        // 2. Non-requester lacking personal AppSeat (D2) cannot reject another actor's gate
        $activeGate = $harness['gate']->createGate(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            requesterActorId: self::REQUESTER_ID,
            requesterRoleId: self::ROLE_ID,
            toolName: 'aifina_create_payment_draft',
            operationId: 'aifina.payments.create_draft',
            ownerCell: 'federated',
            args: ['amount_minor' => 20_000],
            hostScopeHash: self::HOST_SCOPE_HASH,
            requiredTariffSlot: 'app:accounting',
            requiredTariffFeature: 'aifina.core.enabled',
            requiredAppSeat: 'app:accounting',
            requiredPermissions: ['aifina.payment.create'],
            epochsAtCreate: ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1],
            ttlSeconds: 300,
        );
        try {
            $_ = $harness['authorizer']->reject(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                gateId: (string) $activeGate['gate_id'],
                approverActorId: self::APPROVER_ID,
                approverActiveRoleId: self::ROLE_ID,
            );
            self::fail('Expected non-requester lacking AppSeat to fail reject with 403 access.app_seat_required.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.app_seat_required', $problem->errorCode);
        }

        // 3. Requester self-rejection succeeds with matching epochs & zero wildcards even without approver AppSeat
        $selfRejected = $harness['authorizer']->reject(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            gateId: (string) $activeGate['gate_id'],
            approverActorId: self::REQUESTER_ID,
            approverActiveRoleId: self::ROLE_ID,
            reason: 'requester_cancelled',
        );
        self::assertSame('rejected', $selfRejected['status']);
        self::assertSame('requester_cancelled', $selfRejected['reason']);

        // 4. Drifted Redis epoch invalidates pending gate on reject with 409 ai.confirmation_scope_epoch_drift
        $driftGate = $harness['gate']->createGate(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            requesterActorId: self::REQUESTER_ID,
            requesterRoleId: self::ROLE_ID,
            toolName: 'aifina_create_payment_draft',
            operationId: 'aifina.payments.create_draft',
            ownerCell: 'federated',
            args: ['amount_minor' => 30_000],
            hostScopeHash: self::HOST_SCOPE_HASH,
            requiredTariffSlot: 'app:accounting',
            requiredTariffFeature: 'aifina.core.enabled',
            requiredAppSeat: 'app:accounting',
            requiredPermissions: ['aifina.payment.create'],
            epochsAtCreate: ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1],
            ttlSeconds: 300,
        );
        $liveEpochs['rol'] = 2;
        try {
            $_ = $harness['authorizer']->reject(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                gateId: (string) $driftGate['gate_id'],
                approverActorId: self::REQUESTER_ID,
                approverActiveRoleId: self::ROLE_ID,
            );
            self::fail('Expected epoch drift on reject to fail closed with 409 ai.confirmation_scope_epoch_drift.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('ai.confirmation_scope_epoch_drift', $problem->errorCode);
        }
        $driftStatus = $harness['gate']->getGateStatus(self::ACCOUNT_ID, self::COMPANY_ID, (string) $driftGate['gate_id']);
        self::assertSame('invalidated_epoch_drift', $driftStatus['status'] ?? null);
    }

    /**
     * @param list<string> $liveSeats
     * @param array{pol: int, rev: int, rol: int, seat: int} $liveEpochs
     * @return array{gate: ConfirmationGate, authorizer: StrictHitlGateAuthorizer, journal: ActionJournal}
     */
    private function createHarness(
        int &$now,
        int &$wireCommitCalls,
        array &$liveSeats = ['app:accounting'],
        array &$liveEpochs = ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1],
        bool &$forceOccDrift = false,
    ): array {
        /** @var array<string, array<string, mixed>> $gates */
        $gates = [];
        /** @var array<string, array<string, mixed>> $locks */
        $locks = [];
        /** @var list<array<string, mixed>> $journalRows */
        $journalRows = [];

        $gate = ConfirmationGate::forTwoPhase(
            saveGate: static function (array $record) use (&$gates): void {
                $key = $record['account_id'].'|'.$record['company_id'].'|'.$record['gate_id'];
                $gates[$key] = $record;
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

        $journal = ActionJournal::forClosures(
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

        $authorizer = new StrictHitlGateAuthorizer(
            confirmationGate: $gate,
            liveApproverContextResolver: static function () use (&$liveSeats, &$liveEpochs): array {
                return [
                    'account_tariff_status' => 'active',
                    'account_tariff_slots' => ['plan:base', 'app:accounting'],
                    'account_tariff_features' => ['ai.mcp.enabled', 'aifina.core.enabled'],
                    'approver_app_seats' => $liveSeats,
                    'approver_role_capabilities' => ['aifina.payment.create', 'aifina.document.post'],
                    'epochs' => $liveEpochs,
                ];
            },
            wireCommitInvoker: static function (string $cell, string $op, array $args, array $headers) use (&$wireCommitCalls, &$forceOccDrift): array {
                ++$wireCommitCalls;
                if ($forceOccDrift) {
                    throw new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'crm.occ_version_drift',
                        detail: 'Simulated OCC version drift from target cell.',
                        httpStatusOverride: 409,
                    );
                }

                return [
                    'committed' => true,
                    'cell' => $cell,
                    'operation' => $op,
                    'idempotency_key' => $headers['FlexCrm-Idempotency-Key'] ?? '',
                    'expected_version' => $headers['FlexCrm-Expected-Entity-Version'] ?? null,
                    'args' => $args,
                ];
            },
            actionJournalAppender: static function (array $entry) use ($journal): string {
                $appended = $journal->append($entry);

                return $appended['id'];
            },
            clockUnix: static function () use (&$now): int {
                return $now;
            },
            transactionLevelProbe: static fn (): int => 0,
        );

        return [
            'gate' => $gate,
            'authorizer' => $authorizer,
            'journal' => $journal,
        ];
    }
}
