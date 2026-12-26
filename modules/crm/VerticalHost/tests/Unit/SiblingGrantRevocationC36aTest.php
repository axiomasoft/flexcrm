<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use ArrayObject;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Application\Actions\IssueSiblingLaunchTokenAction;
use FlexCrm\Modules\VerticalHost\Application\Services\SiblingSsoDelegationService;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\Events\ExternalSessionRevokedV1;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\ProxymaSiblingGateway;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\SiblingF1ReadOnlyGatewayGuard;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\SiblingServerLaunchAdapter;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\Ed25519SiblingTokenIssuer;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\ParitoneSiblingConfirmationV1;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Targeted C36a / Z281 regression tests:
 * - Terminates old C15 delegation before C16 forwarding upon role, seat, installation, or mapping (m3) revocation.
 * - Re-verifies grant/installation/scope/versions AFTER receiving an upstream response before returning it.
 * - Fails closed for target user AND other employees of the same installation regardless of webhook `delivered`,
 *   while leaving neighboring accounts completely unaffected.
 * - Does not mutate seat counter on role revocation; idempotent retry preserves newer grants and verifies rollback.
 */
final class SiblingGrantRevocationC36aTest extends TestCase
{
    private const string ACCOUNT_A = '01963a80-7c10-7000-8000-112233445566';
    private const string ACCOUNT_B = '01963a80-7c10-7000-8000-999999999999';
    private const string COMPANY_A = '01963a80-7c10-7000-8000-aabbccddeeff';
    private const string COMPANY_B = '01963a80-7c10-7000-8000-bbccddeeff00';
    private const string INSTALL_A = '01963a80-7c10-7000-8000-000000000333';
    private const string INSTALL_B = '01963a80-7c10-7000-8000-000000000444';
    private const string USER_A1 = '01963a80-7c10-7000-8000-000000000777';
    private const string USER_A2 = '01963a80-7c10-7000-8000-000000000778';
    private const string USER_B1 = '01963a80-7c10-7000-8000-000000000888';
    private const string ROLE_A = '01963a80-7c10-7000-8000-000000000901';
    private const string ROLE_A_ALT = '01963a80-7c10-7000-8000-000000000902';
    private const string ROLE_B = '01963a80-7c10-7000-8000-000000000903';
    private const string DEAL_D = '01963a80-7c10-7000-8000-00000000d001';
    private const string INVOICE_B = 'doc_inv_184';
    private const string ORIGIN = 'https://crm.flex1.ru';
    private const string INSTALLATION_HEADER_ID = 'inst-flex-prod-01';
    private const string SESSION_ID = 'sess-c36a-active-01';
    private const string CSRF = 'csrf-c36a-token-01';
    private const string WEBHOOK_SECRET = 'whsec_c36a_test_signing_secret_01';
    private const string TRACEPARENT = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';

    #[Test]
    public function z281_revokes_role_seat_installation_and_mapping_on_clean_copies_before_c16_forwarding(): void
    {
        $scenarios = ['role', 'seat', 'installation', 'mapping_m3'];

        foreach ($scenarios as $scenario) {
            $h = $this->createHarness();
            $ctx = $this->makeContext(self::ACCOUNT_A, self::COMPANY_A, self::USER_A1, self::ROLE_A, policyEpoch: 4);

            $opened = $h->adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D);
            $handle = $opened['context_handle'];
            self::assertSame(1, $h->adapter->activeContextCount());

            $seatCounterBefore = $h->seatCounter;

            if ($scenario === 'role') {
                // Guard: role revocation must reject bumping minValidAppSeatEpoch above current seatEpoch.
                try {
                    $_ = $h->sso->revokeSessions(
                        ctx: $ctx,
                        appSlug: 'aifina',
                        subjectUserId: self::USER_A1,
                        reasonCode: 'role_revoked',
                        minValidAppSeatEpoch: 7,
                        minValidRoleEpoch: 2,
                        revEpoch: 1,
                        seatEpoch: 6,
                    );
                    self::fail('Role revocation must not be allowed to bump seat epoch.');
                } catch (DomainProblem $e) {
                    self::assertSame(422, $e->httpStatus());
                    self::assertSame('vertical_host.role_revocation_must_not_bump_seat_epoch', $e->errorCode);
                }

                // Valid role revocation keeps seat counter/epoch intact (s6 stays 6).
                $h->updateLive(self::ACCOUNT_A, ['active_role_id' => self::ROLE_A_ALT, 'role_epoch' => 2]);
                $_ = $h->sso->revokeSessions(
                    ctx: $ctx,
                    appSlug: 'aifina',
                    subjectUserId: self::USER_A1,
                    reasonCode: 'role_revoked',
                    minValidAppSeatEpoch: 6,
                    minValidRoleEpoch: 2,
                    revEpoch: 1,
                    seatAllocationId: 'seat_s6',
                    seatEpoch: 6,
                );
                self::assertSame($seatCounterBefore, $h->seatCounter, 'Seat counter must not change on role revocation.');
                self::assertSame(6, $h->live[self::ACCOUNT_A]['app_seat_epoch'], 'Seat epoch s6 must stay unchanged on role revocation.');
            } elseif ($scenario === 'seat') {
                $h->updateLive(self::ACCOUNT_A, ['app_seat_allocation_id' => 'seat_s7', 'app_seat_epoch' => 7]);
                $h->seatCounter = 1;
                $_ = $h->sso->revokeSessions(
                    ctx: $ctx,
                    appSlug: 'aifina',
                    subjectUserId: self::USER_A1,
                    reasonCode: 'seat_revoked',
                    minValidAppSeatEpoch: 7,
                    minValidRoleEpoch: 1,
                    revEpoch: 1,
                    seatAllocationId: 'seat_s6',
                    seatEpoch: 6,
                );
            } elseif ($scenario === 'installation') {
                // Transition installation out of readable state WITHOUT changing liveStateResolver yet.
                $h->apps[self::ACCOUNT_A] = $this->makeInstalledApp(
                    self::INSTALL_A,
                    self::ACCOUNT_A,
                    AppLifecycleState::OffboardingExport,
                );
            } else {
                // Revoke/rotate link m3 -> m4 without touching grant epoch.
                $h->updateLive(self::ACCOUNT_A, ['mapping_version' => 4]);
            }

            $upstreamBefore = $h->upstreamCalls;
            try {
                $_ = $h->adapter->executeF1RouteOperation(
                    contextHandle: $handle,
                    ctx: $ctx,
                    operation: 'deals.invoices.list',
                    headers: $this->getHeaders(),
                    sessionId: self::SESSION_ID,
                    expectedCsrfToken: self::CSRF,
                    pathParams: ['dealUuid' => self::DEAL_D],
                    installationId: self::INSTALLATION_HEADER_ID,
                );
                self::fail(sprintf('Scenario "%s" must close old C15 context before C16 forwarding.', $scenario));
            } catch (DomainProblem $e) {
                self::assertContains($e->httpStatus(), [401, 403, 409], "Scenario {$scenario} unexpected status {$e->httpStatus()}");
            }

            self::assertSame($upstreamBefore, $h->upstreamCalls, "Scenario {$scenario} must produce zero upstream C16 calls.");
            self::assertSame(0, $h->adapter->activeContextCount(), "Scenario {$scenario} must purge old C15 context.");
        }
    }

    #[Test]
    public function old_grant_fails_closed_regardless_of_delivered_for_user_and_colleagues_while_neighbor_account_succeeds(): void
    {
        $h = $this->createHarness(webhookMode: 'network_drop');

        $ctxA1 = $this->makeContext(self::ACCOUNT_A, self::COMPANY_A, self::USER_A1, self::ROLE_A, policyEpoch: 4);
        $ctxA2 = $this->makeContext(self::ACCOUNT_A, self::COMPANY_A, self::USER_A2, self::ROLE_A, policyEpoch: 4);
        $ctxB1 = $this->makeContext(self::ACCOUNT_B, self::COMPANY_B, self::USER_B1, self::ROLE_B, policyEpoch: 4);

        // Open active C15 contexts for target user A1, colleague A2 (same installation), and neighbor account B1.
        $hA1 = $h->adapter->openServerContext($ctxA1, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D)['context_handle'];
        $hA2 = $h->adapter->openServerContext($ctxA2, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D)['context_handle'];
        $hB1 = $h->adapter->openServerContext($ctxB1, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D)['context_handle'];

        // Also issue unredeemed 60s launch tokens for A1 and A2 BEFORE revocation.
        $launchA1 = $h->sso->issueLaunchToken(
            ctx: $ctxA1,
            appSlug: 'aifina',
            placementCode: 'aifina_deal_postings_tab',
            activeCapabilities: ['aifina.ledger.read'],
            seatAllocationId: 'seat_s6',
        );
        $launchA2 = $h->sso->issueLaunchToken(
            ctx: $ctxA2,
            appSlug: 'aifina',
            placementCode: 'aifina_deal_postings_tab',
            activeCapabilities: ['aifina.ledger.read'],
            seatAllocationId: 'seat_s6_colleague',
        );

        // Revoke A1 with webhook delivery FAILING (delivered: false, delivery_uncertain).
        // Deliberately leave liveStateResolver stale at app_grant_epoch = 1 to prove authoritative SSO epoch enforcement.
        $revoked = $h->sso->revokeSessions(
            ctx: $ctxA1,
            appSlug: 'aifina',
            subjectUserId: self::USER_A1,
            reasonCode: 'role_revoked',
            minValidAppSeatEpoch: 6,
            minValidRoleEpoch: 2,
            revEpoch: 1,
            mappingVersion: 3,
            assignmentEpoch: 7,
            seatAllocationId: 'seat_s6',
            seatEpoch: 6,
            companyId: self::COMPANY_A,
            activeRoleId: self::ROLE_A,
            aifinaPolicyEpoch: 7,
        );

        self::assertFalse($revoked['delivered']);
        self::assertFalse($revoked['applied']);
        self::assertTrue($revoked['needs_reconciliation']);
        self::assertSame('delivery_uncertain', $revoked['state']);

        // Operator of account A sees lost delivery; neighbor account B does not.
        $opsA = $h->sso->listOperatorRevocationStatuses($ctxA1);
        self::assertCount(1, $opsA);
        self::assertTrue($opsA[0]['needs_reconciliation']);
        self::assertSame([], $h->sso->listOperatorRevocationStatuses($ctxB1));

        $upstreamBefore = $h->upstreamCalls;

        // 1. Target user A1 old C15 context -> 401 auth.sibling_grant_epoch_revoked, 0 upstream calls.
        try {
            $_ = $h->adapter->executeF1RouteOperation(
                contextHandle: $hA1,
                ctx: $ctxA1,
                operation: 'deals.invoices.list',
                headers: $this->getHeaders(),
                sessionId: self::SESSION_ID,
                expectedCsrfToken: self::CSRF,
                pathParams: ['dealUuid' => self::DEAL_D],
                installationId: self::INSTALLATION_HEADER_ID,
            );
            self::fail('Target user A1 old grant must fail closed regardless of delivered=false.');
        } catch (DomainProblem $e) {
            self::assertSame(401, $e->httpStatus());
            self::assertSame('auth.sibling_grant_epoch_revoked', $e->errorCode);
        }

        // 2. Colleague A2 (same installation in account A) old C15 context -> ALSO 401, 0 upstream calls.
        try {
            $_ = $h->adapter->executeF1RouteOperation(
                contextHandle: $hA2,
                ctx: $ctxA2,
                operation: 'deals.invoices.list',
                headers: $this->getHeaders(),
                sessionId: self::SESSION_ID,
                expectedCsrfToken: self::CSRF,
                pathParams: ['dealUuid' => self::DEAL_D],
                installationId: self::INSTALLATION_HEADER_ID,
            );
            self::fail('Other employee A2 of same installation must also fail closed when app_grant_epoch advances.');
        } catch (DomainProblem $e) {
            self::assertSame(401, $e->httpStatus());
            self::assertSame('auth.sibling_grant_epoch_revoked', $e->errorCode);
        }

        self::assertSame($upstreamBefore, $h->upstreamCalls, 'Zero upstream reads for revoked installation.');

        // 3. Both unredeemed launch tokens in account A fail redemption with 401 auth.sibling_grant_epoch_revoked.
        foreach ([$launchA1, $launchA2] as $staleLaunch) {
            try {
                $_ = $h->sso->redeemLaunchToken(
                    launchToken: $staleLaunch['launch_token'],
                    expectedAudience: $staleLaunch['aud'],
                    expectedNonce: $staleLaunch['nonce'],
                    expectedAccountId: self::ACCOUNT_A,
                );
                self::fail('Stale launch_token must fail redemption after grant epoch bump.');
            } catch (DomainProblem $e) {
                self::assertSame(401, $e->httpStatus());
                self::assertSame('auth.sibling_grant_epoch_revoked', $e->errorCode);
            }
        }

        // 4. Neighbor account B1 is completely unaffected and reads successfully.
        $resB = $h->adapter->executeF1RouteOperation(
            contextHandle: $hB1,
            ctx: $ctxB1,
            operation: 'deals.invoices.list',
            headers: $this->getHeaders(),
            sessionId: self::SESSION_ID,
            expectedCsrfToken: self::CSRF,
            pathParams: ['dealUuid' => self::DEAL_D],
            installationId: self::INSTALLATION_HEADER_ID,
        );
        self::assertSame(200, $resB['status']);
        self::assertSame(1, $h->upstreamCalls);
        self::assertSame(1, $h->adapter->activeContextCount(), 'Only neighbor account B context remains active.');
    }

    #[Test]
    public function post_response_reverification_discards_already_received_response_on_inflight_revocation(): void
    {
        $modes = [
            'grant_revoked_undelivered' => [401, 'auth.sibling_grant_epoch_revoked'],
            'mapping_changed_inflight' => [409, 'sibling.response_scope_changed'],
            'role_changed_inflight' => [409, 'sibling.response_scope_changed'],
            'installation_disabled_inflight' => [409, 'vertical_host.app_not_active'],
        ];

        foreach ($modes as $mode => [$expectedStatus, $expectedCode]) {
            $h = $this->createHarness(webhookMode: 'http_503');
            $ctx = $this->makeContext(self::ACCOUNT_A, self::COMPANY_A, self::USER_A1, self::ROLE_A, policyEpoch: 4);
            $handle = $h->adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D)['context_handle'];

            // Trigger revocation DURING upstream transport after upstream already produced a 200 invoice payload.
            $h->onUpstreamCall = function () use ($mode, $h, $ctx): void {
                if ($mode === 'grant_revoked_undelivered') {
                    $_ = $h->sso->revokeSessions(
                        ctx: $ctx,
                        appSlug: 'aifina',
                        subjectUserId: self::USER_A1,
                        reasonCode: 'role_revoked',
                        minValidAppSeatEpoch: 6,
                        minValidRoleEpoch: 2,
                    );
                } elseif ($mode === 'mapping_changed_inflight') {
                    $h->updateLive(self::ACCOUNT_A, ['mapping_version' => 4]);
                } elseif ($mode === 'role_changed_inflight') {
                    $h->updateLive(self::ACCOUNT_A, ['active_role_id' => self::ROLE_A_ALT]);
                } else {
                    $h->apps[self::ACCOUNT_A] = $this->makeInstalledApp(
                        self::INSTALL_A,
                        self::ACCOUNT_A,
                        AppLifecycleState::OffboardingExport,
                    );
                }
            };

            try {
                $_ = $h->adapter->executeDelegatedRead(
                    contextHandle: $handle,
                    ctx: $ctx,
                    method: 'GET',
                    target: '/api/v1/seams/sibling/deals/'.self::DEAL_D.'/invoices',
                );
                self::fail("In-flight mode {$mode} must discard already-received response.");
            } catch (DomainProblem $e) {
                self::assertSame($expectedStatus, $e->httpStatus(), "Mode {$mode} status mismatch");
                self::assertSame($expectedCode, $e->errorCode, "Mode {$mode} code mismatch");
            }

            self::assertSame(1, $h->upstreamCalls, "Mode {$mode} reached upstream once, then discarded response.");
            self::assertSame(0, $h->adapter->activeContextCount(), "Mode {$mode} closed stale C15 context.");
        }
    }

    #[Test]
    public function z281_retry_after_new_admission_preserves_new_grant_blocks_f1_commands_and_verifies_rollback(): void
    {
        $h = $this->createHarness(webhookMode: 'network_drop');
        $ctx = $this->makeContext(self::ACCOUNT_A, self::COMPANY_A, self::USER_A1, self::ROLE_A, policyEpoch: 4);

        // 1. Open initial grant (epoch 1, seat s6, m3).
        $oldHandle = $h->adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D)['context_handle'];

        // 2. Revoke seat s6 -> s7 while webhook is lost.
        $h->updateLive(self::ACCOUNT_A, ['app_seat_allocation_id' => 'seat_s7', 'app_seat_epoch' => 7]);
        $revoked = $h->sso->revokeSessions(
            ctx: $ctx,
            appSlug: 'aifina',
            subjectUserId: self::USER_A1,
            reasonCode: 'seat_revoked',
            minValidAppSeatEpoch: 7,
            minValidRoleEpoch: 1,
            revEpoch: 1,
            mappingVersion: 3,
            assignmentEpoch: 7,
            seatAllocationId: 'seat_s6',
            seatEpoch: 6,
            companyId: self::COMPANY_A,
            activeRoleId: self::ROLE_A,
            aifinaPolicyEpoch: 7,
        );
        self::assertFalse($revoked['delivered']);
        self::assertTrue($revoked['needs_reconciliation']);
        self::assertSame(1, $h->epochBumps[self::ACCOUNT_A]);

        // Old grant has 0 successful reads.
        try {
            $_ = $h->adapter->executeF1RouteOperation(
                contextHandle: $oldHandle,
                ctx: $ctx,
                operation: 'deals.invoices.list',
                headers: $this->getHeaders(),
                sessionId: self::SESSION_ID,
                expectedCsrfToken: self::CSRF,
                pathParams: ['dealUuid' => self::DEAL_D],
                installationId: self::INSTALLATION_HEADER_ID,
            );
            self::fail('Old grant must fail after seat revocation.');
        } catch (DomainProblem $e) {
            self::assertSame(401, $e->httpStatus());
        }
        self::assertSame(0, $h->upstreamCalls);

        // 3. New admission (app_grant_epoch=2, seat s8, m3 preserved) opens a fresh C15 context.
        $h->updateLive(self::ACCOUNT_A, [
            'app_grant_epoch' => 2,
            'app_seat_allocation_id' => 'seat_s8',
            'app_seat_epoch' => 8,
        ]);
        $newHandle = $h->adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D)['context_handle'];

        // 4. Retry the old lost webhook event: receiver confirms `superseded_by_newer_grant`,
        //    epoch is NOT bumped twice, seat is NOT changed twice, and the NEW grant remains valid!
        $h->webhookMode = 'superseded';
        $retried = $h->sso->retryRevocationDelivery($ctx, $revoked['event_id']);
        self::assertSame($revoked['event_id'], $retried['event_id']);
        self::assertSame(1, $h->epochBumps[self::ACCOUNT_A], 'Retry must not bump app_grant_epoch twice.');
        self::assertTrue($retried['applied']);
        self::assertFalse($retried['needs_reconciliation']);
        self::assertSame('superseded_by_newer_grant', $retried['state']);

        // Fresh read on new grant succeeds with verified scope and versions.
        $res = $h->adapter->executeF1RouteOperation(
            contextHandle: $newHandle,
            ctx: $ctx,
            operation: 'deals.invoices.list',
            headers: $this->getHeaders(),
            sessionId: self::SESSION_ID,
            expectedCsrfToken: self::CSRF,
            pathParams: ['dealUuid' => self::DEAL_D],
            installationId: self::INSTALLATION_HEADER_ID,
            expectedOrgId: self::COMPANY_A,
            expectedRole: 'accountant',
        );
        self::assertSame(200, $res['status']);
        self::assertSame(2, $res['versions']['app_grant_epoch']);
        self::assertSame(8, $res['versions']['app_seat_epoch']);
        self::assertSame(3, $res['versions']['mapping_version']);

        // F1 accounting command (POST create/command) remains strictly forbidden (403).
        try {
            $_ = $h->adapter->executeBrowserF1Read(
                contextHandle: $newHandle,
                ctx: $ctx,
                method: 'POST',
                path: '/api/v1/seams/sibling/deals/'.self::DEAL_D.'/invoices',
                headers: $this->postHeaders(),
                sessionId: self::SESSION_ID,
                expectedCsrfToken: self::CSRF,
                rawBody: '{"command":"new_receipt"}',
                installationId: self::INSTALLATION_HEADER_ID,
            );
            self::fail('Accounting commands must be forbidden in F1.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('sibling.f1_write_forbidden', $e->errorCode);
        }

        // 5. Rollback verification: disable disputed path, close installation contexts, verify 503,
        //    confirm mapping/installation preserved, then re-enable and verify clean re-admission.
        $h->adapter->setF1DelegatedReadEnabled(false);
        $closed = $h->adapter->closeAllForInstallation(self::ACCOUNT_A, self::INSTALL_A, 'rollback_close');
        self::assertSame(1, $closed);
        self::assertSame(0, $h->adapter->activeContextCount());

        try {
            $_ = $h->adapter->executeF1RouteOperation(
                contextHandle: $newHandle,
                ctx: $ctx,
                operation: 'deals.invoices.list',
                headers: $this->getHeaders(),
                sessionId: self::SESSION_ID,
                expectedCsrfToken: self::CSRF,
                pathParams: ['dealUuid' => self::DEAL_D],
                installationId: self::INSTALLATION_HEADER_ID,
            );
            self::fail('Disabled F1 path must fail closed during rollback.');
        } catch (DomainProblem $e) {
            self::assertSame(503, $e->httpStatus());
        }

        // Re-enable on compatible version: old handle is still closed (401), new admission succeeds with preserved m3.
        $h->adapter->setF1DelegatedReadEnabled(true);
        try {
            $_ = $h->adapter->executeDelegatedRead(
                contextHandle: $newHandle,
                ctx: $ctx,
                method: 'GET',
                target: '/api/v1/seams/sibling/deals/'.self::DEAL_D.'/invoices',
            );
            self::fail('Closed pre-rollback handle must never reopen.');
        } catch (DomainProblem $e) {
            self::assertSame(401, $e->httpStatus());
            self::assertSame('auth.sibling_context_closed', $e->errorCode);
        }

        $reopened = $h->adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D);
        $afterRollback = $h->adapter->executeF1RouteOperation(
            contextHandle: $reopened['context_handle'],
            ctx: $ctx,
            operation: 'deals.invoices.list',
            headers: $this->getHeaders(),
            sessionId: self::SESSION_ID,
            expectedCsrfToken: self::CSRF,
            pathParams: ['dealUuid' => self::DEAL_D],
            installationId: self::INSTALLATION_HEADER_ID,
        );
        self::assertSame(200, $afterRollback['status']);
        self::assertSame(3, $afterRollback['versions']['mapping_version']);
    }

    #[Test]
    public function c36a01_open_server_context_rejects_toctou_grant_revocation_and_stale_live_epoch(): void
    {
        // Case A: TOCTOU between redeemLaunchToken() and context storage with delivered=false and stale liveStateResolver.
        $h = $this->createHarness(webhookMode: 'network_drop');
        $ctx = $this->makeContext(self::ACCOUNT_A, self::COMPANY_A, self::USER_A1, self::ROLE_A, policyEpoch: 4);

        $revokedInWindow = false;
        $h->onLiveStateResolve = static function () use ($h, $ctx, &$revokedInWindow): void {
            if ($revokedInWindow) {
                return;
            }
            $revokedInWindow = true;
            // Revoke grant while webhook delivery fails (delivered=false), leaving liveStateResolver stale at epoch=1.
            $res = $h->sso->revokeSessions(
                ctx: $ctx,
                appSlug: 'aifina',
                subjectUserId: self::USER_A1,
                reasonCode: 'seat_revoked',
                minValidAppSeatEpoch: 7,
                minValidRoleEpoch: 1,
                revEpoch: 1,
            );
            self::assertFalse($res['delivered']);
            self::assertSame(2, $h->sso->currentAppGrantEpoch(self::ACCOUNT_A, self::INSTALL_A));
        };

        try {
            $_ = $h->adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D);
            self::fail('openServerContext must fail closed when grant epoch advances after redeemLaunchToken.');
        } catch (DomainProblem $e) {
            self::assertSame(401, $e->httpStatus());
            self::assertSame('auth.sibling_grant_epoch_revoked', $e->errorCode);
        }

        self::assertTrue($revokedInWindow);
        self::assertSame(0, $h->adapter->activeContextCount());
        self::assertSame(0, $h->upstreamCalls);
        $lastLog = $h->lastAuditLog();
        self::assertSame('failed_closed', $lastLog['outcome'] ?? null);
        self::assertSame('auth.sibling_grant_epoch_revoked', $lastLog['error_code'] ?? null);

        // Case B: SSO is at app_grant_epoch=2 (token issued & redeemed at epoch=2), but liveStateResolver lags at epoch=1.
        $h->onLiveStateResolve = null;
        try {
            $_ = $h->adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D);
            self::fail('openServerContext must reject lagging live app_grant_epoch when authoritative SSO epoch is ahead.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('auth.policy_epoch_stale', $e->errorCode);
        }

        self::assertSame(0, $h->adapter->activeContextCount());
        self::assertSame(0, $h->upstreamCalls);
        $lastLogB = $h->lastAuditLog();
        self::assertSame('failed_closed', $lastLogB['outcome'] ?? null);
        self::assertSame('auth.policy_epoch_stale', $lastLogB['error_code'] ?? null);
    }

    #[Test]
    public function c36a02_grant_epoch_or_installation_read_failure_fails_closed_with_503_and_closes_context(): void
    {
        // Case A: grantEpochReader throws before C16 in executeDelegatedRead().
        $hA = $this->createHarness();
        $ctx = $this->makeContext(self::ACCOUNT_A, self::COMPANY_A, self::USER_A1, self::ROLE_A, policyEpoch: 4);
        $openedA = $hA->adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D);
        self::assertSame(1, $hA->adapter->activeContextCount());

        $hA->onGrantEpochRead = static function (): void {
            throw new RuntimeException('redis connection lost');
        };

        try {
            $_ = $hA->adapter->executeDelegatedRead(
                contextHandle: $openedA['context_handle'],
                ctx: $ctx,
                method: 'GET',
                target: '/api/v1/seams/sibling/deals/'.self::DEAL_D.'/invoices',
            );
            self::fail('grantEpochReader failure must fail closed with 503 and close disputed context.');
        } catch (DomainProblem $e) {
            self::assertSame(503, $e->httpStatus());
            self::assertSame('auth.sibling_grant_state_unavailable', $e->errorCode);
        }
        self::assertSame(0, $hA->adapter->activeContextCount());
        self::assertSame(0, $hA->upstreamCalls);
        $lastLogA = $hA->lastAuditLog();
        self::assertSame('auth.sibling_grant_state_unavailable', $lastLogA['error_code'] ?? null);

        // Case B: grantEpochReader throws during post-response re-verification (step 13).
        $hB = $this->createHarness();
        $openedB = $hB->adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D);
        $hB->onUpstreamCall = static function () use ($hB): void {
            $hB->onGrantEpochRead = static function (): void {
                throw new RuntimeException('redis connection lost after upstream');
            };
        };

        try {
            $_ = $hB->adapter->executeDelegatedRead(
                contextHandle: $openedB['context_handle'],
                ctx: $ctx,
                method: 'GET',
                target: '/api/v1/seams/sibling/deals/'.self::DEAL_D.'/invoices',
            );
            self::fail('Post-response grantEpochReader failure must discard response and close context.');
        } catch (DomainProblem $e) {
            self::assertSame(503, $e->httpStatus());
            self::assertSame('auth.sibling_grant_state_unavailable', $e->errorCode);
        }
        self::assertSame(1, $hB->upstreamCalls);
        self::assertSame(0, $hB->adapter->activeContextCount());
        $lastLogB = $hB->lastAuditLog();
        self::assertSame('auth.sibling_grant_state_unavailable', $lastLogB['error_code'] ?? null);

        // Case C: grantEpochReader throws during openServerContext() after redeem.
        $hC = $this->createHarness();
        $hC->onLiveStateResolve = static function () use ($hC): void {
            $hC->onGrantEpochRead = static function (): void {
                throw new RuntimeException('redis connection lost on open');
            };
        };

        try {
            $_ = $hC->adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D);
            self::fail('openServerContext must fail closed with 503 when grantEpochReader throws.');
        } catch (DomainProblem $e) {
            self::assertSame(503, $e->httpStatus());
            self::assertSame('auth.sibling_grant_state_unavailable', $e->errorCode);
        }
        self::assertSame(0, $hC->adapter->activeContextCount());
        $lastLogC = $hC->lastAuditLog();
        self::assertSame('failed_closed', $lastLogC['outcome'] ?? null);
        self::assertSame('auth.sibling_grant_state_unavailable', $lastLogC['error_code'] ?? null);

        // Case D: installedApps->findBySlug() throws during executeDelegatedRead() and openServerContext().
        $hD = $this->createHarness();
        $openedD = $hD->adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D);
        $hD->onFindAppBySlug = static function (): void {
            throw new RuntimeException('db connection lost');
        };

        try {
            $_ = $hD->adapter->executeDelegatedRead(
                contextHandle: $openedD['context_handle'],
                ctx: $ctx,
                method: 'GET',
                target: '/api/v1/seams/sibling/deals/'.self::DEAL_D.'/invoices',
            );
            self::fail('installedApps failure during read must fail closed with 503 and close context.');
        } catch (DomainProblem $e) {
            self::assertSame(503, $e->httpStatus());
            self::assertSame('auth.sibling_grant_state_unavailable', $e->errorCode);
        }
        self::assertSame(0, $hD->adapter->activeContextCount());
        self::assertSame(0, $hD->upstreamCalls);

        $hE = $this->createHarness();
        $hE->onLiveStateResolve = static function () use ($hE): void {
            $hE->onFindAppBySlug = static function (): void {
                throw new RuntimeException('db connection lost on open');
            };
        };

        try {
            $_ = $hE->adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D);
            self::fail('installedApps failure during openServerContext must fail closed with 503.');
        } catch (DomainProblem $e) {
            self::assertSame(503, $e->httpStatus());
            self::assertSame('auth.sibling_grant_state_unavailable', $e->errorCode);
        }
        self::assertSame(0, $hE->adapter->activeContextCount());
        $lastLogE = $hE->lastAuditLog();
        self::assertSame('failed_closed', $lastLogE['outcome'] ?? null);
        self::assertSame('auth.sibling_grant_state_unavailable', $lastLogE['error_code'] ?? null);
    }

    #[Test]
    public function z281_assignment_version_change_closes_context_before_c16_and_discards_inflight_response(): void
    {
        // Before C16 forwarding.
        $h1 = $this->createHarness();
        $ctx = $this->makeContext(self::ACCOUNT_A, self::COMPANY_A, self::USER_A1, self::ROLE_A, policyEpoch: 4);
        $opened1 = $h1->adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D);
        $h1->updateLive(self::ACCOUNT_A, ['assignment_version' => 8]);

        try {
            $_ = $h1->adapter->executeDelegatedRead(
                contextHandle: $opened1['context_handle'],
                ctx: $ctx,
                method: 'GET',
                target: '/api/v1/seams/sibling/deals/'.self::DEAL_D.'/invoices',
            );
            self::fail('Changed assignment_version must close C15 context before C16.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('auth.policy_epoch_stale', $e->errorCode);
        }
        self::assertSame(0, $h1->upstreamCalls);
        self::assertSame(0, $h1->adapter->activeContextCount());

        // In-flight during upstream HTTP call (post-response re-verification).
        $h2 = $this->createHarness();
        $opened2 = $h2->adapter->openServerContext($ctx, 'aifina_deal_postings_tab', 'sales.deal:'.self::DEAL_D);
        $h2->onUpstreamCall = static function () use ($h2): void {
            $h2->updateLive(self::ACCOUNT_A, ['assignment_version' => 8]);
        };

        try {
            $_ = $h2->adapter->executeDelegatedRead(
                contextHandle: $opened2['context_handle'],
                ctx: $ctx,
                method: 'GET',
                target: '/api/v1/seams/sibling/deals/'.self::DEAL_D.'/invoices',
            );
            self::fail('In-flight assignment_version change must discard already received response.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('sibling.response_scope_changed', $e->errorCode);
        }
        self::assertSame(1, $h2->upstreamCalls);
        self::assertSame(0, $h2->adapter->activeContextCount());
    }

    private function createHarness(string $webhookMode = 'ok'): C36aTestHarness
    {
        $now = new DateTimeImmutable('2026-12-26T12:00:00Z', new DateTimeZone('UTC'));
        $clock = static fn (): DateTimeImmutable => $now;

        $h = new C36aTestHarness(
            apps: [
                self::ACCOUNT_A => $this->makeInstalledApp(self::INSTALL_A, self::ACCOUNT_A, AppLifecycleState::Active),
                self::ACCOUNT_B => $this->makeInstalledApp(self::INSTALL_B, self::ACCOUNT_B, AppLifecycleState::Active),
            ],
            live: [
                self::ACCOUNT_A => [
                    'active_company_id' => self::COMPANY_A,
                    'active_role_id' => self::ROLE_A,
                    'installed_app_id' => self::INSTALL_A,
                    'app_seat_allocation_id' => 'seat_s6',
                    'seat_expires_at' => '2026-12-31T23:59:59Z',
                    'assignment_version' => 7,
                    'app_grant_epoch' => 1,
                    'rev_epoch' => 1,
                    'policy_epoch' => 4,
                    'role_epoch' => 1,
                    'app_seat_epoch' => 6,
                    'aifina_policy_epoch' => 7,
                    'mapping_version' => 3,
                ],
                self::ACCOUNT_B => [
                    'active_company_id' => self::COMPANY_B,
                    'active_role_id' => self::ROLE_B,
                    'installed_app_id' => self::INSTALL_B,
                    'app_seat_allocation_id' => 'seat_b1',
                    'seat_expires_at' => '2026-12-31T23:59:59Z',
                    'assignment_version' => 7,
                    'app_grant_epoch' => 1,
                    'rev_epoch' => 1,
                    'policy_epoch' => 4,
                    'role_epoch' => 1,
                    'app_seat_epoch' => 6,
                    'aifina_policy_epoch' => 7,
                    'mapping_version' => 3,
                ],
            ],
            epochBumps: [self::ACCOUNT_A => 0, self::ACCOUNT_B => 0],
            webhookMode: $webhookMode,
        );

        $appsRepo = new class($h) implements InstalledAppRepository {
            public function __construct(private C36aTestHarness $h) {}

            public function findBySlug(string $accountId, string $slug): ?InstalledApp
            {
                if ($this->h->onFindAppBySlug !== null) {
                    ($this->h->onFindAppBySlug)($accountId, $slug);
                }
                if ($slug !== 'aifina') {
                    return null;
                }

                return $this->h->apps[$accountId] ?? null;
            }

            public function findByAppCode(string $accountId, string $appCode): ?InstalledApp
            {
                $app = $this->h->apps[$accountId] ?? null;

                return ($app !== null && $app->appCode->value === $appCode) ? $app : null;
            }

            public function listForAccount(string $accountId): array
            {
                return isset($this->h->apps[$accountId]) ? [$this->h->apps[$accountId]] : [];
            }

            public function save(InstalledApp $app): void
            {
                $this->h->apps[$app->accountId] = $app;
            }

            public function appendLifecycleEvent(AppLifecycleEvent $event): void {}
        };

        $tariffGate = new readonly class implements TariffGatePort {
            public function withinRequest(Closure $work): mixed
            {
                return $work($this);
            }

            public function hasFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): bool
            {
                return true;
            }

            public function requireFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): EntitlementDecision
            {
                return new EntitlementDecision($minimumEpoch, false, null);
            }

            public function limitFor(string $accountId, string $quotaKey, bool $write = false, int $minimumEpoch = 1, bool $localEntityCap = false): ?string
            {
                return null;
            }
        };

        $tokenIssuer = Ed25519SiblingTokenIssuer::generateForTesting('k-c36a-1');
        $confirmSeed = str_repeat(chr(29), 32);
        $confirmPub = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($confirmSeed));
        $codec = new ParitoneSiblingConfirmationV1();

        /** @var array<string, int> $epochs */
        $epochs = [];
        /** @var array<string, string> $jtiStore */
        $jtiStore = [];
        /** @var array<string, array{expires_at_ms: int, method: string, target: string}> $replayStore */
        $replayStore = [];

        $gateway = new ProxymaSiblingGateway(
            transport: static function (array $req) use ($h): array {
                if ($req['method'] === 'GET') {
                    return ['status' => 404, 'body' => ''];
                }
                if ($h->webhookMode === 'network_drop') {
                    throw new RuntimeException('simulated network drop');
                }
                if ($h->webhookMode === 'http_503') {
                    return ['status' => 503, 'body' => '{"error":"unavailable"}'];
                }
                /** @var array<string, mixed> $decoded */
                $decoded = json_decode((string) $req['body'], true, 512, JSON_THROW_ON_ERROR);
                if ($h->webhookMode === 'superseded') {
                    return [
                        'status' => 200,
                        'body' => json_encode([
                            'event_id' => $decoded['event_id'],
                            'applied' => true,
                            'duplicate' => false,
                            'status' => 'superseded_by_newer_grant',
                            'affected_grants' => 0,
                            'preserved_newer_grants' => 1,
                        ], JSON_THROW_ON_ERROR),
                    ];
                }

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'event_id' => $decoded['event_id'],
                        'applied' => true,
                        'duplicate' => false,
                        'status' => 'applied',
                        'affected_grants' => 1,
                        'preserved_newer_grants' => 0,
                    ], JSON_THROW_ON_ERROR),
                ];
            },
            webhookSigningSecret: self::WEBHOOK_SECRET,
        );

        $sso = new SiblingSsoDelegationService(
            installedApps: $appsRepo,
            tokenIssuer: $tokenIssuer,
            tariffGate: $tariffGate,
            grantEpochReader: static function (string $key) use (&$epochs, $h): int {
                if ($h->onGrantEpochRead !== null) {
                    ($h->onGrantEpochRead)($key);
                }

                return $epochs[$key] ?? 1;
            },
            grantEpochIncrementer: static function (string $key) use (&$epochs, $h): int {
                $next = ($epochs[$key] ?? 1) + 1;
                $epochs[$key] = $next;
                if (str_contains($key, self::ACCOUNT_A)) {
                    $h->epochBumps[self::ACCOUNT_A]++;
                } elseif (str_contains($key, self::ACCOUNT_B)) {
                    $h->epochBumps[self::ACCOUNT_B]++;
                }

                return $next;
            },
            launchJtiStore: static function (string $key, string $nonce, int $ttl) use (&$jtiStore): void {
                $jtiStore[$key] = $nonce;
            },
            launchJtiAtomicConsumer: static function (string $key) use (&$jtiStore): ?string {
                if (! isset($jtiStore[$key])) {
                    return null;
                }
                $nonce = $jtiStore[$key];
                unset($jtiStore[$key]);

                return $nonce;
            },
            revocationWebhookSender: static fn (ExternalSessionRevokedV1 $ev): array => $gateway->deliverSessionRevokedWebhook(
                event: $ev,
                deadlineMonotonicNs: 90_000_000_000,
                nowMonotonicNs: 1_000_000_000,
                unixTimestamp: 1_800_000_000,
            ),
            clock: $clock,
            revocationReceiptReader: static fn (ExternalSessionRevokedV1 $ev): array => $gateway->readSessionRevokedReceipt(
                eventId: $ev->eventId,
                deadlineMonotonicNs: 90_000_000_000,
                nowMonotonicNs: 1_000_000_000,
                unixTimestamp: 1_800_000_000,
            ),
            inMemoryRevocationState: new ArrayObject(),
        );

        $launchAction = new IssueSiblingLaunchTokenAction(
            ssoService: $sso,
            seatContextResolver: static function (OperationContext $ctx) use ($h): array {
                $live = $h->live[$ctx->accountId->value];

                return [
                    'capabilities' => ['aifina.ledger.read'],
                    'seat_allocation_id' => $live['app_seat_allocation_id'],
                    'seat_account_id' => $ctx->accountId->value,
                    'seat_holder_user_id' => $ctx->actorUserId->value,
                    'seat_active_company_id' => $live['active_company_id'],
                    'seat_active_role_id' => $live['active_role_id'],
                    'seat_expires_at' => $live['seat_expires_at'],
                    'rev_epoch' => $live['rev_epoch'],
                    'role_epoch' => $live['role_epoch'],
                    'app_seat_epoch' => $live['app_seat_epoch'],
                    'expected_app_seat_epoch' => $live['app_seat_epoch'],
                    'expected_policy_epoch' => $live['policy_epoch'],
                    'seat_read_only_over_quota' => false,
                    'is_account_owner' => false,
                    'entitled_features' => [SiblingSsoDelegationService::FEATURE_AIFINA_FEDERATION],
                    'pool_occupancy' => [
                        'pool_id' => '01963a80-7c10-7000-8000-00000000p001',
                        'owner_matches' => true,
                        'granted' => '50',
                        'used' => '1',
                        'held' => '0',
                        'active_count' => 1,
                        'available' => '49',
                        'consistent' => true,
                        'active_allocation_ids' => [$live['app_seat_allocation_id']],
                    ],
                ];
            },
            clock: $clock,
        );

        $adapter = new SiblingServerLaunchAdapter(
            launchAction: $launchAction,
            ssoService: $sso,
            liveStateResolver: static function (OperationContext $ctx) use ($h): array {
                if ($h->onLiveStateResolve !== null) {
                    ($h->onLiveStateResolve)($ctx);
                }

                return $h->live[$ctx->accountId->value];
            },
            confirmationCodec: $codec,
            f1GatewayGuard: new SiblingF1ReadOnlyGatewayGuard(
                allowedOrigins: [self::ORIGIN],
                enabled: true,
                expectedInstallationId: self::INSTALLATION_HEADER_ID,
                requireHostHeader: true,
            ),
            auditLogger: static function (array $entry) use ($h): void {
                $h->auditLogs[] = $entry;
            },
            clock: $clock,
            confirmationIssuer: static fn (array $req): string => $codec->sign($confirmSeed, 'kid-c36a-1', $req),
            verifyingKeysProvider: static fn (): array => ['kid-c36a-1' => $confirmPub],
            replayJournalChecker: static function (string $jti, int $nowMs, string $method, string $target) use (&$replayStore): void {
                ParitoneSiblingConfirmationV1::consumeJtiSingleUse($replayStore, $jti, $nowMs, $method, $target);
            },
            httpTransport: static function (string $method, string $target) use ($h): array {
                $h->upstreamCalls++;
                if ($h->onUpstreamCall !== null) {
                    ($h->onUpstreamCall)();
                }

                return [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => json_encode([
                        'data' => [
                            'dealUuid' => self::DEAL_D,
                            'orgId' => self::COMPANY_A,
                            'role' => 'accountant',
                            'invoices' => [
                                [
                                    'invoiceId' => self::INVOICE_B,
                                    'number' => '184',
                                    'date' => '2026-12-16',
                                    'totalGross' => ['minor' => '250000', 'currency' => 'RUB'],
                                    'paid' => ['minor' => '0', 'currency' => 'RUB'],
                                    'balance' => ['minor' => '250000', 'currency' => 'RUB'],
                                ],
                            ],
                        ],
                        'meta' => ['nextCursor' => null],
                    ], JSON_THROW_ON_ERROR),
                ];
            },
            f1DelegatedReadEnabled: true,
            dealAccessChecker: static fn (OperationContext $ctx, string $dealUuid): bool => $dealUuid === self::DEAL_D,
        );

        $h->adapter = $adapter;
        $h->sso = $sso;

        return $h;
    }

    private function makeInstalledApp(string $id, string $accountId, AppLifecycleState $state): InstalledApp
    {
        $now = new DateTimeImmutable('2026-12-26T12:00:00Z', new DateTimeZone('UTC'));

        return new InstalledApp(
            id: $id,
            accountId: $accountId,
            appCode: AppCode::fromString('axiomasoft.aifina'),
            slug: 'aifina',
            deliveryTier: 'external_app',
            trustTier: 'first_party_sibling',
            tariffSlot: 'app:accounting',
            companionExternalSlot: null,
            lifecycleState: $state,
            installedVersion: '2.4.0',
            seedChecksumSha256: str_repeat('b', 64),
            manifestSnapshot: (new AiFinaFederatedModule())->readManifestJson(),
            installedBy: '01960000-0000-7000-8000-000000000001',
            installedAt: $now,
            updatedAt: $now,
        );
    }

    private function makeContext(
        string $accountId,
        string $companyId,
        string $userId,
        string $roleId,
        int $policyEpoch = 4,
    ): OperationContext {
        return new OperationContext(
            accountId: SdkUuidV7::fromString($accountId),
            activeCompanyId: SdkUuidV7::fromString($companyId),
            companyMode: 'single',
            visibleCompanyIds: [$companyId],
            actorUserId: SdkUuidV7::fromString($userId),
            activeRoleId: SdkUuidV7::fromString($roleId),
            orgScopeLtree: 'root.sales',
            licensedAppSlots: ['app:accounting'],
            policyEpoch: $policyEpoch,
            operationId: SdkUuidV7::fromString('01963a80-7c10-7000-8000-00000000aa01'),
            idempotencyKey: 'idem-c36a-1',
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: 90_000_000_000,
            channel: 'rest',
            callerCell: 'crm',
        );
    }

    /** @return array<string, string> */
    private function getHeaders(): array
    {
        return [
            'Origin' => self::ORIGIN,
            'Host' => 'crm.flex1.ru',
            'Sec-Fetch-Site' => 'same-origin',
        ];
    }

    /** @return array<string, string> */
    private function postHeaders(): array
    {
        return [
            'Origin' => self::ORIGIN,
            'Host' => 'crm.flex1.ru',
            'Sec-Fetch-Site' => 'same-origin',
            'X-Csrf-Token' => self::CSRF,
            'Content-Type' => 'application/json',
        ];
    }
}

final class C36aTestHarness
{
    public SiblingServerLaunchAdapter $adapter;
    public SiblingSsoDelegationService $sso;
    public int $upstreamCalls = 0;
    public int $seatCounter = 2;
    public ?Closure $onUpstreamCall = null;
    public ?Closure $onLiveStateResolve = null;
    public ?Closure $onGrantEpochRead = null;
    public ?Closure $onFindAppBySlug = null;
    /** @var list<array<string, mixed>> */
    public array $auditLogs = [];

    /**
     * @param array<string, InstalledApp> $apps
     * @param array<string, array{
     *   active_company_id: string,
     *   active_role_id: string,
     *   installed_app_id: string,
     *   app_seat_allocation_id: string,
     *   seat_expires_at: string,
     *   assignment_version: int,
     *   app_grant_epoch: int,
     *   rev_epoch: int,
     *   policy_epoch: int,
     *   role_epoch: int,
     *   app_seat_epoch: int,
     *   aifina_policy_epoch: ?int,
     *   mapping_version: int
     * }> $live
     * @param array<string, int> $epochBumps
     */
    public function __construct(
        public array $apps,
        public array $live,
        public array $epochBumps,
        public string $webhookMode = 'ok',
    ) {}

    /** @return array<string, mixed> */
    public function lastAuditLog(): array
    {
        $last = end($this->auditLogs);

        return is_array($last) ? $last : [];
    }

    /**
     * @param array{
     *   active_company_id?: string,
     *   active_role_id?: string,
     *   installed_app_id?: string,
     *   app_seat_allocation_id?: string,
     *   seat_expires_at?: string,
     *   assignment_version?: int,
     *   app_grant_epoch?: int,
     *   rev_epoch?: int,
     *   policy_epoch?: int,
     *   role_epoch?: int,
     *   app_seat_epoch?: int,
     *   aifina_policy_epoch?: ?int,
     *   mapping_version?: int
     * } $patch
     */
    public function updateLive(string $accountId, array $patch): void
    {
        $current = $this->live[$accountId];
        $this->live[$accountId] = [
            'active_company_id' => $patch['active_company_id'] ?? $current['active_company_id'],
            'active_role_id' => $patch['active_role_id'] ?? $current['active_role_id'],
            'installed_app_id' => $patch['installed_app_id'] ?? $current['installed_app_id'],
            'app_seat_allocation_id' => $patch['app_seat_allocation_id'] ?? $current['app_seat_allocation_id'],
            'seat_expires_at' => $patch['seat_expires_at'] ?? $current['seat_expires_at'],
            'assignment_version' => $patch['assignment_version'] ?? $current['assignment_version'],
            'app_grant_epoch' => $patch['app_grant_epoch'] ?? $current['app_grant_epoch'],
            'rev_epoch' => $patch['rev_epoch'] ?? $current['rev_epoch'],
            'policy_epoch' => $patch['policy_epoch'] ?? $current['policy_epoch'],
            'role_epoch' => $patch['role_epoch'] ?? $current['role_epoch'],
            'app_seat_epoch' => $patch['app_seat_epoch'] ?? $current['app_seat_epoch'],
            'aifina_policy_epoch' => array_key_exists('aifina_policy_epoch', $patch) ? $patch['aifina_policy_epoch'] : $current['aifina_policy_epoch'],
            'mapping_version' => $patch['mapping_version'] ?? $current['mapping_version'],
        ];
    }
}
