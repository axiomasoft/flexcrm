<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\SiblingF1ReadOnlyGatewayGuard;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\SiblingF3WriteAdmissionGuard;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\ParitoneSiblingConfirmationV1;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SiblingF3WriteAdmissionGuardTest extends TestCase
{
    private const int NOW = 1_800_000_000;
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';
    private const string COMPANY_A = '01940000-0000-7000-8000-000000000002';
    private const string COMPANY_B = '01940000-0000-7000-8000-000000000099';
    private const string DEAL_ID = '01940000-0000-7000-8000-000000000012';
    private const string DIR_ID = 'dir_01J00000000000000000000006';
    private const string USER_ID = '01940000-0000-7000-8000-0000000000aa';
    private const string ROLE_ID = '01940000-0000-7000-8000-0000000000bb';
    private const string OP_ID = '01940000-0000-7000-8000-000000000030';
    private const string ORIGIN = 'https://crm.example.test';
    private const string CSRF = 'csrf-f3-valid-token';
    private const string SEAT_ID = 'seat_acc_01';
    private const string INSTALLATION_ID = 'inst-cloud-01';
    private const string KID = 'f3-key-1';

    private string $seed;
    private string $publicKey;
    private ParitoneSiblingConfirmationV1 $codec;
    private JcsCanonicalizer $jcs;

    protected function setUp(): void
    {
        $this->seed = str_repeat(chr(11), 32);
        $this->publicKey = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($this->seed));
        $this->codec = new ParitoneSiblingConfirmationV1();
        $this->jcs = new JcsCanonicalizer();
    }

    #[Test]
    public function defaults_to_disabled_and_keeps_f1_guard_read_only(): void
    {
        $guard = new SiblingF3WriteAdmissionGuard([self::ORIGIN]);
        self::assertFalse($guard->isEnabled());

        $payload = $this->loadZ287Payload();
        $rawBody = $this->jcs->canonicalizeValue($payload, true);
        $path = $this->draftPath();
        $replay = [];

        try {
            $_ = $guard->authorizeBeforeWrite(
                method: 'POST',
                path: $path,
                headers: $this->validHeaders(),
                rawBody: $rawBody,
                sessionId: 'sess-ok',
                expectedCsrfToken: self::CSRF,
                ctx: $this->makeContext(),
                targetProfile: SiblingF3WriteAdmissionGuard::PROFILE_F3,
                confirmationToken: $this->signToken($payload, $rawBody),
                verifyingKeysByKid: [self::KID => $this->publicKey],
                nowUnix: self::NOW,
                grantedCapabilities: ['doc.primary.draft'],
                visibleDirectionIds: [self::DIR_ID],
                seatAllocationId: self::SEAT_ID,
                seatAccessMode: 'read_write',
                seatReadOnlyOverQuota: false,
                aifinaLeaseConfirmed: true,
                currentAifinaPolicyEpoch: 7,
                currentMappingVersion: 3,
                currentAssignmentEpoch: 1,
                currentAppSeatEpoch: 6,
                expectedAppSeatEpoch: 6,
                roleEpoch: 2,
                appGrantEpoch: 1,
                replayStore: $replay,
            );
            self::fail('Expected default-disabled F3 guard to return 503.');
        } catch (DomainProblem $e) {
            self::assertSame(503, $e->httpStatus());
            self::assertSame('sibling.f3_profile_disabled', $e->errorCode);
        }

        // F1 read-only guard MUST still reject the dedicated F3 route.
        $f1Guard = new SiblingF1ReadOnlyGatewayGuard([self::ORIGIN], enabled: true);
        try {
            $_ = $f1Guard->authorizeBeforeForward(
                'POST',
                $path,
                $this->validHeaders(),
                'sess-ok',
                self::CSRF,
            );
            self::fail('Expected F1 read-only guard to reject F3 write route.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('sibling.f1_write_forbidden', $e->errorCode);
        }
    }

    #[Test]
    public function admits_valid_manual_f3_request_and_strips_sensitive_headers(): void
    {
        $guard = $this->enabledGuard();
        $payload = $this->loadZ287Payload();
        $rawBody = $this->jcs->canonicalizeValue($payload, true);
        $path = $this->draftPath();
        $replay = [];

        $result = $guard->authorizeBeforeWrite(
            method: 'POST',
            path: $path,
            headers: $this->validHeaders(['Cookie' => 'sid=secret', 'X-Correlation-Id' => 'corr-1']),
            rawBody: $rawBody,
            sessionId: 'sess-ok',
            expectedCsrfToken: self::CSRF,
            ctx: $this->makeContext(),
            targetProfile: SiblingF3WriteAdmissionGuard::PROFILE_F3,
            confirmationToken: $this->signToken($payload, $rawBody),
            verifyingKeysByKid: [self::KID => $this->publicKey],
            nowUnix: self::NOW,
            grantedCapabilities: ['doc.primary.read', 'doc.primary.draft'],
            visibleDirectionIds: [self::DIR_ID],
            seatAllocationId: self::SEAT_ID,
            seatAccessMode: 'read_write',
            seatReadOnlyOverQuota: false,
            aifinaLeaseConfirmed: true,
            currentAifinaPolicyEpoch: 7,
            currentMappingVersion: 3,
            currentAssignmentEpoch: 1,
            currentAppSeatEpoch: 6,
            expectedAppSeatEpoch: 6,
            roleEpoch: 2,
            appGrantEpoch: 1,
            replayStore: $replay,
            configuredLeaderMode: 'command',
            installationId: self::INSTALLATION_ID,
        );

        self::assertSame('f3_draft_v2', $result['profile']);
        self::assertSame('commerce.invoice.create_draft', $result['operation']);
        self::assertSame($payload['basisKeySha256'], $result['basis_key_sha256']);
        self::assertSame($payload['attempt']['attemptKey'], $result['attempt_key']);
        self::assertSame($payload['attempt']['bodyDigestSha256'], $result['body_digest_sha256']);
        self::assertArrayNotHasKey('Cookie', $result['forwarded_headers']);
        self::assertArrayNotHasKey('X-CSRF-Token', $result['forwarded_headers']);
        self::assertArrayNotHasKey('Origin', $result['forwarded_headers']);
        self::assertSame('corr-1', $result['forwarded_headers']['X-Correlation-Id']);
        self::assertCount(1, $replay);
    }

    #[Test]
    public function rejects_f2_target_confirm_invoice_and_legacy_route_with_zero_effects_z285(): void
    {
        $guard = $this->enabledGuard();
        $payload = $this->loadZ287Payload();
        $rawBody = $this->jcs->canonicalizeValue($payload, true);
        $replay = [];

        $cases = [
            'f2_profile' => [
                'path' => $this->draftPath(),
                'profile' => 'f2_read_v1',
                'action' => 'confirmInvoice',
                'code' => 'sibling.f3_target_profile_forbidden',
            ],
            'f1_profile' => [
                'path' => $this->draftPath(),
                'profile' => 'f1_read_v1',
                'action' => null,
                'code' => 'sibling.f3_target_profile_forbidden',
            ],
            'legacy_route' => [
                'path' => '/api/v1/seams/sibling/deals/'.self::DEAL_ID.'/invoices',
                'profile' => SiblingF3WriteAdmissionGuard::PROFILE_F3,
                'action' => 'confirmInvoice',
                'code' => 'sibling.f3_legacy_route_forbidden',
            ],
            'confirm_invoice_on_old_screen' => [
                'path' => '/api/v1/seams/sibling/invoice/form-preview',
                'profile' => SiblingF3WriteAdmissionGuard::PROFILE_F3,
                'action' => 'confirmInvoice',
                'code' => 'sibling.f3_target_profile_forbidden',
            ],
            'mcp_route' => [
                'path' => '/mcp/v1',
                'profile' => SiblingF3WriteAdmissionGuard::PROFILE_F3,
                'action' => null,
                'code' => 'sibling.f3_mcp_forbidden',
            ],
        ];

        $versions = [
            'crm_policy_epoch' => 4,
            'aifina_policy_epoch' => 7,
            'mapping_version' => 3,
            'assignment_epoch' => 1,
            'app_seat_epoch' => 6,
            'role_epoch' => 2,
            'app_grant_epoch' => 1,
        ];

        foreach ($cases as $name => $case) {
            try {
                $_ = $guard->authorizeBeforeWrite(
                    method: 'POST',
                    path: $case['path'],
                    headers: $this->validHeaders(),
                    rawBody: $rawBody,
                    sessionId: 'sess-ok',
                    expectedCsrfToken: self::CSRF,
                    ctx: $this->makeContext(),
                    targetProfile: $case['profile'],
                    confirmationToken: $this->signToken($payload, $rawBody),
                    verifyingKeysByKid: [self::KID => $this->publicKey],
                    nowUnix: self::NOW,
                    grantedCapabilities: ['doc.primary.draft'],
                    visibleDirectionIds: [self::DIR_ID],
                    seatAllocationId: self::SEAT_ID,
                    seatAccessMode: 'read_write',
                    seatReadOnlyOverQuota: false,
                    aifinaLeaseConfirmed: true,
                    currentAifinaPolicyEpoch: 7,
                    currentMappingVersion: 3,
                    currentAssignmentEpoch: 1,
                    currentAppSeatEpoch: 6,
                    expectedAppSeatEpoch: 6,
                    roleEpoch: 2,
                    appGrantEpoch: 1,
                    replayStore: $replay,
                    installationId: self::INSTALLATION_ID,
                    requestedAction: $case['action'],
                );
                self::fail("Case {$name} should have been rejected.");
            } catch (DomainProblem $e) {
                self::assertSame(403, $e->httpStatus(), $name);
                self::assertSame($case['code'], $e->errorCode, $name);
                $refusal = SiblingF3WriteAdmissionGuard::buildRefusalEnvelope(
                    $e,
                    $versions,
                    '/deals/'.self::DEAL_ID.'/invoices/b',
                );
                self::assertSame($e->httpStatus(), $refusal['status']);
                self::assertSame(0, $refusal['effects']['write_requests']);
                self::assertSame(0, $refusal['effects']['intents_created']);
                self::assertSame(0, $refusal['effects']['drafts_created']);
                self::assertSame(0, $refusal['effects']['leases_acquired']);
                self::assertSame(0, $refusal['effects']['dispatches_sent']);
                self::assertSame('/deals/'.self::DEAL_ID.'/invoices/b', $refusal['recovery']['back_route']);
                self::assertSame($versions, $refusal['versions']);
            }
        }
        self::assertSame([], $replay);
    }

    #[Test]
    public function rejects_bad_origin_csrf_role_smuggled_header_and_background_event_without_delegation(): void
    {
        $guard = $this->enabledGuard();
        $payload = $this->loadZ287Payload();
        $rawBody = $this->jcs->canonicalizeValue($payload, true);
        $replay = [];

        // Missing CSRF
        $this->assertDenied(403, 'sibling.csrf_invalid', fn () => $guard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(['X-CSRF-Token' => 'wrong']), $rawBody, 'sess-ok', self::CSRF,
            $this->makeContext(), SiblingF3WriteAdmissionGuard::PROFILE_F3, $this->signToken($payload, $rawBody),
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.draft'], [self::DIR_ID],
            self::SEAT_ID, 'read_write', false, true, 7, 3, 1, 6, 6, 2, 1, $replay, 'command', self::INSTALLATION_ID,
        ));

        // Bad Origin
        $this->assertDenied(403, 'sibling.origin_forbidden', fn () => $guard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(['Origin' => 'https://evil.test']), $rawBody, 'sess-ok', self::CSRF,
            $this->makeContext(), SiblingF3WriteAdmissionGuard::PROFILE_F3, $this->signToken($payload, $rawBody),
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.draft'], [self::DIR_ID],
            self::SEAT_ID, 'read_write', false, true, 7, 3, 1, 6, 6, 2, 1, $replay, 'command', self::INSTALLATION_ID,
        ));

        // Browser-supplied sibling token smuggling
        $this->assertDenied(403, 'sibling.client_header_forbidden', fn () => $guard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(['X-Axioma-Sibling-Token' => 'smuggled']), $rawBody, 'sess-ok', self::CSRF,
            $this->makeContext(), SiblingF3WriteAdmissionGuard::PROFILE_F3, $this->signToken($payload, $rawBody),
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.draft'], [self::DIR_ID],
            self::SEAT_ID, 'read_write', false, true, 7, 3, 1, 6, 6, 2, 1, $replay, 'command', self::INSTALLATION_ID,
        ));

        // Read-only role (only doc.primary.read)
        $this->assertDenied(403, 'access.missing_sibling_capability', fn () => $guard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(), $rawBody, 'sess-ok', self::CSRF,
            $this->makeContext(), SiblingF3WriteAdmissionGuard::PROFILE_F3, $this->signToken($payload, $rawBody),
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.read', 'aifina.ledger.read'], [self::DIR_ID],
            self::SEAT_ID, 'read_write', false, true, 7, 3, 1, 6, 6, 2, 1, $replay, 'command', self::INSTALLATION_ID,
        ));

        // Background event without delegation approval
        $eventPayload = $payload;
        $eventPayload['attempt']['leaderMode'] = 'event';
        $eventPayload['attempt']['delegationRef'] = 'dlg_unapproved_01';
        $eventBody = $this->jcs->canonicalizeValue($eventPayload, true);
        $this->assertDenied(403, 'sibling.f3_background_delegation_forbidden', fn () => $guard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(), $eventBody, 'sess-ok', self::CSRF,
            $this->makeContext(), SiblingF3WriteAdmissionGuard::PROFILE_F3, $this->signToken($eventPayload, $eventBody),
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.draft'], [self::DIR_ID],
            self::SEAT_ID, 'read_write', false, true, 7, 3, 1, 6, 6, 2, 1, $replay, 'event', self::INSTALLATION_ID,
        ));

        // Manual command mode with service actor
        $this->assertDenied(403, 'sibling.f3_human_actor_required', fn () => $guard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(), $rawBody, 'sess-ok', self::CSRF,
            $this->makeContext(), SiblingF3WriteAdmissionGuard::PROFILE_F3,
            $this->signToken($payload, $rawBody, ['actor_kind' => 'service']),
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.draft'], [self::DIR_ID],
            self::SEAT_ID, 'read_write', false, true, 7, 3, 1, 6, 6, 2, 1, $replay, 'command', self::INSTALLATION_ID,
        ));

        // Over-quota seat
        $this->assertDenied(403, 'sibling.f3_seat_read_only', fn () => $guard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(), $rawBody, 'sess-ok', self::CSRF,
            $this->makeContext(), SiblingF3WriteAdmissionGuard::PROFILE_F3, $this->signToken($payload, $rawBody),
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.draft'], [self::DIR_ID],
            self::SEAT_ID, 'read_only_degraded', true, true, 7, 3, 1, 6, 6, 2, 1, $replay, 'command', self::INSTALLATION_ID,
        ));

        self::assertSame([], $replay);
    }

    #[Test]
    public function rejects_foreign_k4_h4_upd503_company_swap_jti_replay_and_stale_p7_z292(): void
    {
        $guard = $this->enabledGuard();
        $payload = $this->loadZ287Payload();
        $rawBody = $this->jcs->canonicalizeValue($payload, true);
        $replay = [];

        // Foreign k4 in confirmation binding
        $this->assertDenied(403, 'sibling.f3_binding_mismatch', fn () => $guard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(), $rawBody, 'sess-ok', self::CSRF,
            $this->makeContext(), SiblingF3WriteAdmissionGuard::PROFILE_F3,
            $this->signToken($payload, $rawBody, ['binding_overrides' => ['attempt_key' => str_repeat('a', 64)]]),
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.draft'], [self::DIR_ID],
            self::SEAT_ID, 'read_write', false, true, 7, 3, 1, 6, 6, 2, 1, $replay, 'command', self::INSTALLATION_ID,
        ));

        // Foreign h4 in confirmation binding (e.g. 33550 vs 34050)
        $this->assertDenied(403, 'sibling.f3_binding_mismatch', fn () => $guard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(), $rawBody, 'sess-ok', self::CSRF,
            $this->makeContext(), SiblingF3WriteAdmissionGuard::PROFILE_F3,
            $this->signToken($payload, $rawBody, ['binding_overrides' => ['body_digest_sha256' => str_repeat('b', 64)]]),
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.draft'], [self::DIR_ID],
            self::SEAT_ID, 'read_write', false, true, 7, 3, 1, 6, 6, 2, 1, $replay, 'command', self::INSTALLATION_ID,
        ));

        // Unapproved targetKind UPD_503
        $updPayload = $payload;
        $updPayload['basis']['targetKind'] = 'UPD_503';
        $updBody = $this->jcs->canonicalizeValue($updPayload, true);
        $this->assertDenied(422, 'sibling.f3_unapproved_target_kind', fn () => $guard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(), $updBody, 'sess-ok', self::CSRF,
            $this->makeContext(), SiblingF3WriteAdmissionGuard::PROFILE_F3,
            $this->signToken($updPayload, $updBody),
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.draft'], [self::DIR_ID],
            self::SEAT_ID, 'read_write', false, true, 7, 3, 1, 6, 6, 2, 1, $replay, 'command', self::INSTALLATION_ID,
        ));

        // Z292: unconfirmed Aifina lease (2 occupied seats)
        $this->assertDenied(409, 'sibling.f3_aifina_lease_unconfirmed', fn () => $guard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(), $rawBody, 'sess-ok', self::CSRF,
            $this->makeContext(), SiblingF3WriteAdmissionGuard::PROFILE_F3, $this->signToken($payload, $rawBody),
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.draft'], [self::DIR_ID],
            self::SEAT_ID, 'read_write', false, false, 7, 3, 1, 6, 6, 2, 1, $replay, 'command', self::INSTALLATION_ID,
        ));

        // Company swap A -> B with token issued for A
        $this->assertDenied(403, 'sibling.f3_company_mismatch', fn () => $guard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(), $rawBody, 'sess-ok', self::CSRF,
            $this->makeContext(self::COMPANY_B), SiblingF3WriteAdmissionGuard::PROFILE_F3, $this->signToken($payload, $rawBody),
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.draft'], [self::DIR_ID],
            self::SEAT_ID, 'read_write', false, true, 7, 3, 1, 6, 6, 2, 1, $replay, 'command', self::INSTALLATION_ID,
        ));

        // Z292: late p7 confirmation after revocation to p9
        $tokenP7 = $this->signToken($payload, $rawBody, ['jti' => '01940000-0000-7000-8000-000000000777', 'aifina_policy_epoch' => 7]);
        $this->assertDenied(409, 'auth.policy_epoch_stale', fn () => $guard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(), $rawBody, 'sess-ok', self::CSRF,
            $this->makeContext(), SiblingF3WriteAdmissionGuard::PROFILE_F3, $tokenP7,
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.draft'], [self::DIR_ID],
            self::SEAT_ID, 'read_write', false, true, 9, 3, 1, 6, 6, 2, 1, $replay, 'command', self::INSTALLATION_ID,
        ));

        // Replay of old jti from a prior read request
        $replayedJti = '01940000-0000-7000-8000-000000000888';
        $replay[$replayedJti] = [
            'expires_at_ms' => (self::NOW + 30) * 1000,
            'method' => 'GET',
            'target' => '/api/v1/seams/sibling/deals/'.self::DEAL_ID.'/invoices',
        ];
        $this->assertDenied(401, 'auth.sibling_token_replayed', fn () => $guard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(), $rawBody, 'sess-ok', self::CSRF,
            $this->makeContext(), SiblingF3WriteAdmissionGuard::PROFILE_F3,
            $this->signToken($payload, $rawBody, ['jti' => $replayedJti, 'aifina_policy_epoch' => 9]),
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.draft'], [self::DIR_ID],
            self::SEAT_ID, 'read_write', false, true, 9, 3, 1, 6, 6, 2, 1, $replay, 'command', self::INSTALLATION_ID,
        ));

        // Fresh authorization at p9 in company A succeeds
        $ok = $guard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(), $rawBody, 'sess-ok', self::CSRF,
            $this->makeContext(), SiblingF3WriteAdmissionGuard::PROFILE_F3,
            $this->signToken($payload, $rawBody, ['jti' => '01940000-0000-7000-8000-000000000999', 'aifina_policy_epoch' => 9]),
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.draft'], [self::DIR_ID],
            self::SEAT_ID, 'read_write', false, true, 9, 3, 1, 6, 6, 2, 1, $replay, 'command', self::INSTALLATION_ID,
        );
        self::assertSame('f3_draft_v2', $ok['profile']);
        self::assertSame(9, $ok['versions']['aifina_policy_epoch']);

        // Approved background event delegation succeeds ONLY when flag AND delegationRef are present
        $eventGuard = $this->enabledGuard(backgroundApproved: true);
        $eventPayload = $payload;
        $eventPayload['attempt']['leaderMode'] = 'event';
        $eventPayload['attempt']['delegationRef'] = 'dlg_approved_01';
        $eventBody = $this->jcs->canonicalizeValue($eventPayload, true);
        $eventOk = $eventGuard->authorizeBeforeWrite(
            'POST', $this->draftPath(), $this->validHeaders(), $eventBody, 'sess-ok', self::CSRF,
            $this->makeContext(), SiblingF3WriteAdmissionGuard::PROFILE_F3,
            $this->signToken($eventPayload, $eventBody, ['jti' => '01940000-0000-7000-8000-00000000099a', 'aifina_policy_epoch' => 9]),
            [self::KID => $this->publicKey], self::NOW, ['doc.primary.draft'], [self::DIR_ID],
            self::SEAT_ID, 'read_write', false, true, 9, 3, 1, 6, 6, 2, 1, $replay, 'event', self::INSTALLATION_ID,
        );
        self::assertSame('event', $eventOk['leader_mode']);
        self::assertSame('dlg_approved_01', $eventOk['delegation_ref']);
    }

    private function enabledGuard(bool $backgroundApproved = false): SiblingF3WriteAdmissionGuard
    {
        return new SiblingF3WriteAdmissionGuard(
            allowedOrigins: [self::ORIGIN],
            enabled: true,
            backgroundDelegationApproved: $backgroundApproved,
            expectedInstallationId: self::INSTALLATION_ID,
            requireHostHeader: true,
        );
    }

    private function draftPath(): string
    {
        return '/api/v1/seams/sibling/deals/'.self::DEAL_ID.'/invoices/draft-v2';
    }

    /**
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    private function validHeaders(array $extra = []): array
    {
        return [
            'Origin' => self::ORIGIN,
            'Host' => 'crm.example.test',
            'Sec-Fetch-Site' => 'same-origin',
            'X-CSRF-Token' => self::CSRF,
            'Content-Type' => 'application/json',
            ...$extra,
        ];
    }

    private function makeContext(string $activeCompanyId = self::COMPANY_A): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString($activeCompanyId),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_A, self::COMPANY_B],
            actorUserId: SdkUuidV7::fromString(self::USER_ID),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.hq',
            licensedAppSlots: ['plan:base', 'app:accounting'],
            policyEpoch: 4,
            operationId: SdkUuidV7::fromString(self::OP_ID),
            idempotencyKey: 'idem-'.self::OP_ID,
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: 90_000_000_000,
            channel: 'rest',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function loadZ287Payload(): array
    {
        $file = dirname(__DIR__, 5).'/contracts/crm/aifina/commerce-invoice-draft.v2.examples.json';
        $raw = file_get_contents($file);
        self::assertIsString($raw);
        /** @var array{positive: array{Z287_command_X_rev4_P3: array<string, mixed>}} $decoded */
        $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);

        return $decoded['positive']['Z287_command_X_rev4_P3'];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array{jti?: string, actor_kind?: string, aifina_policy_epoch?: int, binding_overrides?: array<string, mixed>} $overrides
     */
    private function signToken(array $payload, string $rawBody, array $overrides = []): string
    {
        /** @var array<string, mixed> $attempt */
        $attempt = $payload['attempt'];
        $binding = [
            'profile' => SiblingF3WriteAdmissionGuard::PROFILE_F3,
            'method' => 'POST',
            'operation' => SiblingF3WriteAdmissionGuard::OPERATION_CREATE_DRAFT,
            'target' => $this->draftPath(),
            'body_sha256' => hash('sha256', $rawBody),
            'basis_key_sha256' => $payload['basisKeySha256'],
            'attempt_key' => $attempt['attemptKey'],
            'body_digest_sha256' => $attempt['bodyDigestSha256'],
            'snapshot_revision' => $attempt['snapshotRevision'],
            'leader_mode' => $attempt['leaderMode'],
            'delegation_ref' => $attempt['delegationRef'],
            'mapping_version' => 3,
            'assignment_epoch' => 1,
            'seat_allocation_id' => self::SEAT_ID,
            'seat_epoch' => 6,
        ];
        foreach ($overrides['binding_overrides'] ?? [] as $k => $v) {
            $binding[$k] = $v;
        }

        return $this->codec->sign($this->seed, self::KID, [
            'iss' => ParitoneSiblingConfirmationV1::DEFAULT_ISSUER,
            'aud' => ParitoneSiblingConfirmationV1::DEFAULT_AUDIENCE,
            'jti' => $overrides['jti'] ?? '01940000-0000-7000-8000-000000000555',
            'iat' => self::NOW,
            'exp' => self::NOW + 30,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
            'subject_id' => self::USER_ID,
            'active_role_id' => self::ROLE_ID,
            'actor_kind' => $overrides['actor_kind'] ?? 'human',
            'sibling_policy_epoch' => 4,
            'aifina_policy_epoch' => $overrides['aifina_policy_epoch'] ?? 7,
            'request_binding' => $binding,
        ]);
    }

    /**
     * @param callable(): mixed $fn
     */
    private function assertDenied(int $status, string $errorCode, callable $fn): void
    {
        try {
            $_ = $fn();
            self::fail("Expected {$status} {$errorCode}.");
        } catch (DomainProblem $e) {
            self::assertSame($status, $e->httpStatus());
            self::assertSame($errorCode, $e->errorCode);
        }
    }
}
