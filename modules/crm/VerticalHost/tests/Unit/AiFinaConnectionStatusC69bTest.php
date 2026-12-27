<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * C69b regression tests for `aifina_settings_panel` read-only connection status diagnostics
 * (`Z309`, `Z311`).
 *
 * Explicit stub notice: upstream Aifina API status probes, seat pool snapshots, and
 * `integration.aifina_sync_intents` rows are simulated via closures/arrays for isolated
 * VerticalHost verification.
 */
final class AiFinaConnectionStatusC69bTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_A = '01960000-0000-7000-8000-000000000201';
    private const string COMPANY_B = '01960000-0000-7000-8000-000000000202';
    private const string USER_ID = '01960000-0000-7000-8000-000000000777';
    private const string INSTALL_ID = 'inst_01J00000000000000000000001';
    private const string ORG_A = 'org_01J00000000000000000000001';
    private const string ORG_B = 'org_01J00000000000000000000002';
    private const string O4_ID = '01960000-0000-7000-8000-000000000404';
    private const string OWNER_CONTACT = 'owner-ops@example.invalid';

    #[Test]
    public function registersConnectionStatusReadUnderSettingsManageWithoutRebindOrTransferRights(): void
    {
        $spec = AiFinaFederatedModule::connectionStatusReadSpec();

        self::assertSame('aifina_settings_panel', $spec['placement_code']);
        self::assertSame('connection.status.v1', $spec['contract_version']);
        self::assertSame('GET', $spec['method']);
        self::assertSame('/federated/v1/connection/status', $spec['path']);
        self::assertSame('settings.module.panel', $spec['slot']);
        self::assertSame('aifina.settings.manage', $spec['required_capability']);
        self::assertTrue($spec['required_app_seat']);
        self::assertSame('accounting.aifina_federation.enabled', $spec['min_tariff_feature']);
        self::assertTrue($spec['read_only']);
        self::assertFalse($spec['allows_rebind']);
        self::assertFalse($spec['grants_transfer_rights']);
        self::assertTrue($spec['single_pair_only']);
        self::assertFalse($spec['fallback_allowed']);
        self::assertSame('/settings', $spec['return_parent']);

        self::assertNotContains(
            'aifina_settings_panel',
            AiFinaFederatedModule::F1_ENABLED_PLACEMENT_CODES,
        );
    }

    #[Test]
    public function z309ReportsUnknownO4ApiUnavailableForbidsRebindAndRecoversAfterQ4(): void
    {
        $module = new AiFinaFederatedModule();
        $app = $this->makeInstalledApp($module->readManifestJson());
        $ctx = $this->makeContext(companyId: self::COMPANY_A, roleEpoch: 7, appSeatEpoch: 3);
        $now = new DateTimeImmutable('2026-12-27T10:30:00Z');

        // 1. Unknown o4 + API unavailable -> warning/unavailable, pair preserved, zero rebind/transfer/effects.
        $degraded = $module->authorizeAndExecuteConnectionStatusRead(
            app: $app,
            ctx: $ctx,
            pairBindings: [$this->validBinding()],
            apiStatusFetcher: static fn (): array => [
                'reachable' => false,
                'error_code' => 'upstream_timeout',
            ],
            syncIntents: [
                [
                    'operation_id' => self::O4_ID,
                    'company_id' => self::COMPANY_A,
                    'org_id' => self::ORG_A,
                    'delivery_state' => 'uncertain',
                    'cursor_seq' => 12,
                    'attempt_count' => 2,
                    'q4_verified' => false,
                    'last_error_code' => 'response_lost',
                    'updated_at' => '2026-12-27T10:25:00Z',
                ],
            ],
            localReconciliationPosition: [
                'cursor_seq' => 12,
                'status' => 'matched_zero_drift',
                'executed_at' => '2026-12-27T10:00:00Z',
                'diff_gross_minor' => 0,
            ],
            seatSnapshot: $this->validSeatSnapshot(),
            permissionsVersion: 'rv_7',
            nowUtc: $now,
        );

        self::assertSame('unavailable', $degraded['overall_status']);
        self::assertSame('unavailable', $degraded['api']['status']);
        self::assertFalse($degraded['api']['reachable']);
        self::assertSame('m3', $degraded['pair']['mapping_version']);
        self::assertSame(self::ORG_A, $degraded['pair']['org_id']);
        self::assertSame(1, $degraded['pair']['binding_count']);
        self::assertSame('active', $degraded['seat']['status']);
        self::assertTrue($degraded['intents']['has_unfinished_intent']);
        self::assertTrue($degraded['intents']['has_unknown_o4']);
        self::assertSame(1, $degraded['intents']['unknown_o4_count']);
        self::assertContains('api_unavailable', $degraded['warnings']);
        self::assertContains('unfinished_sync_intent', $degraded['warnings']);
        self::assertContains('unknown_o4_outcome', $degraded['warnings']);
        self::assertSame('verify_o4_and_retry_diagnostics', $degraded['recovery_action']);
        self::assertTrue($degraded['existing_pair_preserved']);
        self::assertFalse($degraded['allows_rebind']);
        self::assertFalse($degraded['grants_transfer_rights']);
        self::assertSame(0, $degraded['effects_created']);
        self::assertSame('rv_7', $degraded['permissions_version']);
        self::assertSame(7, $degraded['policy_epoch']);
        self::assertSame('/settings', $degraded['return_parent']);

        // 2. Attempt rebind and org change even WITH aifina.settings.manage -> 403, pair preserved, 0 effects.
        $fetcherCalls = 0;
        foreach ([['rebind', null], ['check_connection', self::ORG_B]] as [$action, $targetOrg]) {
            try {
                $_ = $module->authorizeAndExecuteConnectionStatusRead(
                    app: $app,
                    ctx: $ctx,
                    pairBindings: [$this->validBinding()],
                    apiStatusFetcher: static function () use (&$fetcherCalls): array {
                        ++$fetcherCalls;

                        return [];
                    },
                    requestedAction: $action,
                    targetOrgId: $targetOrg,
                    permissionsVersion: 'rv_7',
                    nowUtc: $now,
                );
                self::fail(sprintf('Expected 403 rebind refusal for action=%s targetOrg=%s.', $action, (string) $targetOrg));
            } catch (DomainProblem $problem) {
                self::assertSame(403, $problem->httpStatus());
                self::assertSame('aifina.connection_rebind_forbidden', $problem->errorCode);
                self::assertSame('rv_7', $problem->context['permissions_version']);
                self::assertSame('/settings', $problem->context['return_parent']);
                self::assertTrue($problem->context['existing_pair_preserved']);
                self::assertFalse($problem->context['allows_rebind']);
                self::assertFalse($problem->context['grants_transfer_rights']);
                self::assertSame(0, $problem->context['effects_created']);
            }
        }
        self::assertSame(0, $fetcherCalls);

        // 3. After API recovery and q4 verification -> healthy, single pair, 0 effects.
        $healthy = $module->authorizeAndExecuteConnectionStatusRead(
            app: $app,
            ctx: $ctx,
            pairBindings: [$this->validBinding()],
            apiStatusFetcher: fn (): array => $this->validApiProbe($now, lastPos: 12),
            syncIntents: [
                [
                    'operation_id' => self::O4_ID,
                    'company_id' => self::COMPANY_A,
                    'org_id' => self::ORG_A,
                    'delivery_state' => 'posted_confirmed',
                    'cursor_seq' => 12,
                    'attempt_count' => 2,
                    'q4_verified' => true,
                    'updated_at' => '2026-12-27T10:29:00Z',
                ],
            ],
            localReconciliationPosition: [
                'cursor_seq' => 12,
                'status' => 'matched_zero_drift',
                'executed_at' => '2026-12-27T10:29:30Z',
                'diff_gross_minor' => 0,
            ],
            seatSnapshot: $this->validSeatSnapshot(),
            permissionsVersion: 'rv_7',
            nowUtc: $now,
        );

        self::assertSame('healthy', $healthy['overall_status']);
        self::assertSame([], $healthy['warnings']);
        self::assertSame('none', $healthy['recovery_action']);
        self::assertTrue($healthy['api']['reachable']);
        self::assertTrue($healthy['api']['fresh']);
        self::assertTrue($healthy['reconciliation']['position_in_sync']);
        self::assertFalse($healthy['intents']['has_unfinished_intent']);
        self::assertFalse($healthy['intents']['has_unknown_o4']);
        self::assertSame(0, $healthy['effects_created']);
    }

    #[Test]
    public function rejectsTwoBindingsMissingBindingUnconfirmedM3AndStaleOrMismatchedApiResponse(): void
    {
        $module = new AiFinaFederatedModule();
        $app = $this->makeInstalledApp($module->readManifestJson());
        $ctx = $this->makeContext(companyId: self::COMPANY_A, roleEpoch: 7, appSeatEpoch: 3);
        $now = new DateTimeImmutable('2026-12-27T10:30:00Z');

        // Two bindings -> 409 ambiguous, existing bindings preserved.
        try {
            $_ = $module->resolveConnectionStatusRead(
                app: $app,
                ctx: $ctx,
                pairBindings: [
                    $this->validBinding(),
                    $this->validBinding(orgId: self::ORG_B, installationId: 'inst_01J00000000000000000000002'),
                ],
                permissionsVersion: 'rv_7',
            );
            self::fail('Expected 409 for ambiguous two bindings.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('aifina.connection_pair_ambiguous', $problem->errorCode);
            self::assertSame(2, $problem->context['binding_count']);
            self::assertTrue($problem->context['existing_pair_preserved']);
            self::assertSame('contact_owner', $problem->context['recovery_action']);
            self::assertSame(self::OWNER_CONTACT, $problem->context['owner_contact']);
            self::assertSame(0, $problem->context['effects_created']);
        }

        // Zero bindings -> 409 missing.
        try {
            $_ = $module->resolveConnectionStatusRead(app: $app, ctx: $ctx, pairBindings: [], permissionsVersion: 'rv_7');
            self::fail('Expected 409 for missing binding.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('aifina.connection_pair_missing', $problem->errorCode);
            self::assertSame(0, $problem->context['effects_created']);
        }

        // Unconfirmed m3 -> 409.
        try {
            $_ = $module->resolveConnectionStatusRead(
                app: $app,
                ctx: $ctx,
                pairBindings: [$this->validBinding(mappingConfirmed: false)],
                permissionsVersion: 'rv_7',
            );
            self::fail('Expected 409 for unconfirmed m3.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('aifina.connection_mapping_unconfirmed', $problem->errorCode);
            self::assertTrue($problem->context['existing_pair_preserved']);
        }

        // Stale API response (20 minutes old) -> warning with stale_api_response (not healthy).
        $stale = $module->authorizeAndExecuteConnectionStatusRead(
            app: $app,
            ctx: $ctx,
            pairBindings: [$this->validBinding()],
            apiStatusFetcher: fn (): array => $this->validApiProbe($now->modify('-1200 seconds'), lastPos: 11),
            localReconciliationPosition: [
                'cursor_seq' => 12,
                'status' => 'matched_zero_drift',
                'executed_at' => '2026-12-27T10:25:00Z',
                'diff_gross_minor' => 0,
            ],
            permissionsVersion: 'rv_7',
            maxApiAgeSeconds: 300,
            nowUtc: $now,
        );
        self::assertSame('warning', $stale['overall_status']);
        self::assertSame('stale', $stale['api']['status']);
        self::assertFalse($stale['api']['fresh']);
        self::assertSame(1200, $stale['api']['age_seconds']);
        self::assertContains('stale_api_response', $stale['warnings']);
        self::assertContains('reconciliation_position_lagging', $stale['warnings']);
        self::assertFalse($stale['reconciliation']['position_in_sync']);

        // Upstream API response from another org / old mapping -> 409 pair mismatch.
        try {
            $_ = $module->authorizeAndExecuteConnectionStatusRead(
                app: $app,
                ctx: $ctx,
                pairBindings: [$this->validBinding()],
                apiStatusFetcher: fn (): array => $this->validApiProbe($now, lastPos: 12, orgId: self::ORG_B),
                permissionsVersion: 'rv_7',
                nowUtc: $now,
            );
            self::fail('Expected 409 for upstream org mismatch.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('aifina.connection_pair_mismatch', $problem->errorCode);
            self::assertTrue($problem->context['existing_pair_preserved']);
            self::assertSame(0, $problem->context['effects_created']);
        }
    }

    #[Test]
    public function scrubsSecretsRejectsForeignCompanyIntentsAndSurfacesOwnerContactWhenDecisionPending(): void
    {
        $module = new AiFinaFederatedModule();
        $app = $this->makeInstalledApp($module->readManifestJson());
        $ctx = $this->makeContext(companyId: self::COMPANY_A, roleEpoch: 7, appSeatEpoch: 3);
        $now = new DateTimeImmutable('2026-12-27T10:30:00Z');

        // Secret key inside upstream API response -> 422 payload unsafe.
        try {
            $_ = $module->authorizeAndExecuteConnectionStatusRead(
                app: $app,
                ctx: $ctx,
                pairBindings: [$this->validBinding()],
                apiStatusFetcher: fn (): array => [
                    ...$this->validApiProbe($now, lastPos: 12),
                    'nested' => ['access_token' => 'redacted-test-value'],
                ],
                permissionsVersion: 'rv_7',
                nowUtc: $now,
            );
            self::fail('Expected 422 for secret field in API status payload.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('aifina.connection_status_payload_unsafe', $problem->errorCode);
        }

        // Foreign company intent row -> 403, zero cross-company disclosure.
        try {
            $_ = $module->authorizeAndExecuteConnectionStatusRead(
                app: $app,
                ctx: $ctx,
                pairBindings: [$this->validBinding()],
                apiStatusFetcher: fn (): array => $this->validApiProbe($now, lastPos: 12),
                syncIntents: [
                    [
                        'operation_id' => self::O4_ID,
                        'company_id' => self::COMPANY_B,
                        'delivery_state' => 'pending',
                    ],
                ],
                permissionsVersion: 'rv_7',
                nowUtc: $now,
            );
            self::fail('Expected 403 for foreign company sync intent.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('aifina.connection_status_access_denied', $problem->errorCode);
        }

        // Pending owner decision surfaces contact without fabricating approval.
        $pendingOwner = $module->authorizeAndExecuteConnectionStatusRead(
            app: $app,
            ctx: $ctx,
            pairBindings: [$this->validBinding(ownerDecisionConfirmed: false)],
            apiStatusFetcher: fn (): array => $this->validApiProbe($now, lastPos: 12),
            localReconciliationPosition: [
                'cursor_seq' => 12,
                'status' => 'matched_zero_drift',
                'executed_at' => '2026-12-27T10:29:00Z',
                'diff_gross_minor' => 0,
            ],
            permissionsVersion: 'rv_7',
            nowUtc: $now,
        );
        self::assertSame('warning', $pendingOwner['overall_status']);
        self::assertContains('owner_decision_pending', $pendingOwner['warnings']);
        self::assertSame('contact_owner', $pendingOwner['recovery_action']);
        self::assertSame(self::OWNER_CONTACT, $pendingOwner['pair']['owner_contact']);
    }

    #[Test]
    public function z311ClosesDelayedDeliveryOnRevocationAndIsolatesPlacementTogglesAcrossAllFourPlaces(): void
    {
        $module = new AiFinaFederatedModule();
        $app = $this->makeInstalledApp($module->readManifestJson());
        $ctx = $this->makeContext(companyId: self::COMPANY_A, roleEpoch: 7, appSeatEpoch: 3);
        $now = new DateTimeImmutable('2026-12-27T10:30:00Z');

        $revokedStates = [
            'feature_removed' => [
                'app' => $app,
                'context' => $this->makeContext(companyId: self::COMPANY_A, features: [], roleEpoch: 8, appSeatEpoch: 3),
                'pair_bindings' => [$this->validBinding()],
                'expected_status' => 403,
            ],
            'seat_removed_even_owner' => [
                'app' => $app,
                'context' => $this->makeContext(companyId: self::COMPANY_A, assignedSlots: [], isOwner: true, roleEpoch: 8, appSeatEpoch: 4),
                'pair_bindings' => [$this->validBinding()],
                'expected_status' => 403,
            ],
            'capability_revoked' => [
                'app' => $app,
                'context' => $this->makeContext(companyId: self::COMPANY_A, caps: ['aifina.ledger.read', 'aifina.reconciliation.read'], roleEpoch: 8, appSeatEpoch: 3),
                'pair_bindings' => [$this->validBinding()],
                'expected_status' => 403,
            ],
            'company_switched' => [
                'app' => $app,
                'context' => $this->makeContext(companyId: self::COMPANY_B, roleEpoch: 7, appSeatEpoch: 3),
                'pair_bindings' => [$this->validBinding()],
                'expected_status' => 403,
            ],
            'role_epoch_bumped' => [
                'app' => $app,
                'context' => $this->makeContext(companyId: self::COMPANY_A, roleEpoch: 8, appSeatEpoch: 3),
                'pair_bindings' => [$this->validBinding()],
                'expected_status' => 403,
            ],
            'placement_disabled_for_company' => [
                'app' => $app,
                'context' => $ctx,
                'pair_bindings' => [$this->validBinding()],
                'disabled_placements_by_company' => [self::COMPANY_A => ['aifina_settings_panel']],
                'expected_status' => 403,
            ],
            'adapter_version_changed' => [
                'app' => $app,
                'context' => $ctx,
                'pair_bindings' => [$this->validBinding()],
                'adapter_version' => 'v99',
                'expected_status' => 403,
            ],
            'f1_profile_re_enabled' => [
                'app' => $app,
                'context' => $ctx,
                'pair_bindings' => [$this->validBinding()],
                'f1_read_only_profile' => true,
                'expected_status' => 403,
            ],
            'pair_became_ambiguous' => [
                'app' => $app,
                'context' => $ctx,
                'pair_bindings' => [
                    $this->validBinding(),
                    $this->validBinding(orgId: self::ORG_B, installationId: 'inst_01J00000000000000000000002'),
                ],
                'expected_status' => 409,
            ],
        ];

        foreach ($revokedStates as $label => $postState) {
            $expectedStatus = $postState['expected_status'];
            unset($postState['expected_status']);
            $postState['permissions_version'] = 'rv_8';

            try {
                $_ = $module->authorizeAndExecuteConnectionStatusRead(
                    app: $app,
                    ctx: $ctx,
                    pairBindings: [$this->validBinding()],
                    apiStatusFetcher: fn (): array => $this->validApiProbe($now, lastPos: 12),
                    postFlightStateProvider: static fn (): array => $postState,
                    permissionsVersion: 'rv_7',
                    nowUtc: $now,
                );
                self::fail(sprintf('Expected delayed delivery rejection for %s.', $label));
            } catch (DomainProblem $problem) {
                self::assertSame($expectedStatus, $problem->httpStatus(), $label);
                self::assertSame('rv_8', $problem->context['permissions_version'], $label);
                self::assertSame('/settings', $problem->context['return_parent'], $label);
                self::assertSame(0, $problem->context['effects_created'], $label);
            }
        }

        // Disabling aifina_settings_panel in company A leaves other 3 placements active and company B untouched.
        $allFour = [
            'aifina_counterparty_balance_widget',
            'aifina_company_reconciliation_tab',
            'aifina_ks2_accounting_tab',
            'aifina_settings_panel',
        ];
        $allCaps = ['aifina.ledger.read', 'aifina.reconciliation.read', 'aifina.settings.manage'];

        $inCompanyA = array_map(
            static fn ($d): string => $d->placementId,
            $module->resolveInstalledPlacements(
                app: $app,
                ctx: $this->makeContext(companyId: self::COMPANY_A, caps: $allCaps, slot: '*'),
                f1ReadOnlyProfile: false,
                enabledPlacementCodes: $allFour,
                disabledPlacementsByCompany: [self::COMPANY_A => ['aifina_settings_panel']],
            ),
        );
        sort($inCompanyA);
        self::assertSame([
            'aifina_company_reconciliation_tab',
            'aifina_counterparty_balance_widget',
            'aifina_ks2_accounting_tab',
        ], $inCompanyA);

        $inCompanyB = array_map(
            static fn ($d): string => $d->placementId,
            $module->resolveInstalledPlacements(
                app: $app,
                ctx: $this->makeContext(companyId: self::COMPANY_B, caps: $allCaps, slot: '*'),
                f1ReadOnlyProfile: false,
                enabledPlacementCodes: $allFour,
                disabledPlacementsByCompany: [self::COMPANY_A => ['aifina_settings_panel']],
            ),
        );
        self::assertContains('aifina_settings_panel', $inCompanyB);

        // Disabling any of the other 3 placements leaves aifina_settings_panel active.
        foreach (['aifina_counterparty_balance_widget', 'aifina_company_reconciliation_tab', 'aifina_ks2_accounting_tab'] as $other) {
            $resolved = array_map(
                static fn ($d): string => $d->placementId,
                $module->resolveInstalledPlacements(
                    app: $app,
                    ctx: $this->makeContext(companyId: self::COMPANY_A, caps: $allCaps, slot: '*'),
                    f1ReadOnlyProfile: false,
                    enabledPlacementCodes: $allFour,
                    disabledPlacementsByCompany: [self::COMPANY_A => [$other]],
                ),
            );
            self::assertContains('aifina_settings_panel', $resolved, $other);
            self::assertNotContains($other, $resolved, $other);
        }

        // After new admission (restored roleEpoch=9, cap, seat, feature), diagnostics work again with 0 effects.
        $restoredCtx = $this->makeContext(companyId: self::COMPANY_A, roleEpoch: 9, appSeatEpoch: 5);
        $rechecked = $module->authorizeAndExecuteConnectionStatusRead(
            app: $app,
            ctx: $restoredCtx,
            pairBindings: [$this->validBinding()],
            apiStatusFetcher: fn (): array => $this->validApiProbe($now, lastPos: 12),
            localReconciliationPosition: [
                'cursor_seq' => 12,
                'status' => 'matched_zero_drift',
                'executed_at' => '2026-12-27T10:29:00Z',
                'diff_gross_minor' => 0,
            ],
            permissionsVersion: 'rv_9',
            nowUtc: $now,
        );
        self::assertSame('healthy', $rechecked['overall_status']);
        self::assertSame('rv_9', $rechecked['permissions_version']);
        self::assertSame(0, $rechecked['effects_created']);
    }

    #[Test]
    public function devC7401PreservesSourceUnknownO4WarningEvenWhenLocalSyncIntentsEmpty(): void
    {
        $module = new AiFinaFederatedModule();
        $app = $this->makeInstalledApp($module->readManifestJson());
        $ctx = $this->makeContext(companyId: self::COMPANY_A, roleEpoch: 7, appSeatEpoch: 3);
        $now = new DateTimeImmutable('2026-12-27T10:30:00Z');
        $recon = [
            'cursor_seq' => 12,
            'status' => 'matched_zero_drift',
            'executed_at' => '2026-12-27T10:29:00Z',
            'diff_gross_minor' => 0,
        ];

        $result = $module->authorizeAndExecuteConnectionStatusRead(
            app: $app,
            ctx: $ctx,
            pairBindings: [$this->validBinding()],
            apiStatusFetcher: fn (): array => [
                ...$this->validApiProbe($now, lastPos: 12),
                'has_unknown_o4' => true,
                'unfinished_intent_count' => 1,
                'q4_verified' => false,
                'warnings' => ['unfinished_intent_o4_unknown'],
            ],
            syncIntents: [],
            localReconciliationPosition: $recon,
            seatSnapshot: $this->validSeatSnapshot(),
            permissionsVersion: 'rv_7',
            nowUtc: $now,
        );

        $this->assertMatchesConnectionStatusSchema($result);
        self::assertSame('warning', $result['overall_status']);
        self::assertContains('unknown_o4_outcome', $result['warnings']);
        self::assertContains('unfinished_sync_intent', $result['warnings']);
        self::assertTrue($result['intents']['has_unknown_o4']);
        self::assertTrue($result['intents']['has_unfinished_intent']);
        self::assertSame(1, $result['intents']['unknown_o4_count']);
        self::assertSame(1, $result['intents']['unfinished_count']);
        self::assertTrue($result['intents']['source_has_unknown_o4']);
        self::assertSame(1, $result['intents']['source_unfinished_count']);
        self::assertFalse($result['intents']['source_q4_verified']);
        self::assertSame(['unknown_o4_outcome'], $result['api']['source_warnings']);
        self::assertSame('verify_o4_and_retry_diagnostics', $result['recovery_action']);
        self::assertSame(0, $result['effects_created']);

        // Upstream unfinished_intent_present alias without o4 unknown -> unfinished_sync_intent warning.
        $presentOnly = $module->authorizeAndExecuteConnectionStatusRead(
            app: $app,
            ctx: $ctx,
            pairBindings: [$this->validBinding()],
            apiStatusFetcher: fn (): array => [
                ...$this->validApiProbe($now, lastPos: 12),
                'has_unknown_o4' => false,
                'unfinished_intent_count' => 2,
                'q4_verified' => true,
                'warnings' => ['unfinished_intent_present'],
            ],
            syncIntents: [],
            localReconciliationPosition: $recon,
            seatSnapshot: $this->validSeatSnapshot(),
            permissionsVersion: 'rv_7',
            nowUtc: $now,
        );

        $this->assertMatchesConnectionStatusSchema($presentOnly);
        self::assertSame('warning', $presentOnly['overall_status']);
        self::assertContains('unfinished_sync_intent', $presentOnly['warnings']);
        self::assertNotContains('unknown_o4_outcome', $presentOnly['warnings']);
        self::assertFalse($presentOnly['intents']['has_unknown_o4']);
        self::assertSame(2, $presentOnly['intents']['unfinished_count']);

        // After source clears unknown o4 and unfinished count -> healthy.
        $cleared = $module->authorizeAndExecuteConnectionStatusRead(
            app: $app,
            ctx: $ctx,
            pairBindings: [$this->validBinding()],
            apiStatusFetcher: fn (): array => [
                ...$this->validApiProbe($now, lastPos: 12),
                'has_unknown_o4' => false,
                'unfinished_intent_count' => 0,
                'q4_verified' => true,
                'warnings' => [],
            ],
            syncIntents: [],
            localReconciliationPosition: $recon,
            seatSnapshot: $this->validSeatSnapshot(),
            permissionsVersion: 'rv_7',
            nowUtc: $now,
        );

        $this->assertMatchesConnectionStatusSchema($cleared);
        self::assertSame('healthy', $cleared['overall_status']);
        self::assertSame([], $cleared['warnings']);
        self::assertFalse($cleared['intents']['has_unknown_o4']);
        self::assertFalse($cleared['intents']['source_has_unknown_o4']);
    }

    #[Test]
    public function devC7402RejectsAllUnifiedForbiddenRequisiteAndCredentialKeysWith422(): void
    {
        $module = new AiFinaFederatedModule();
        $app = $this->makeInstalledApp($module->readManifestJson());
        $ctx = $this->makeContext(companyId: self::COMPANY_A, roleEpoch: 7, appSeatEpoch: 3);
        $now = new DateTimeImmutable('2026-12-27T10:30:00Z');

        $requisiteKeys = [
            'inn',
            'kpp',
            'ogrn',
            'iban',
            'bik',
            'account_number',
            'accountnumber',
            'grant_bearer',
            'bearer',
            'privatekey',
        ];

        foreach ($requisiteKeys as $key) {
            self::assertContains($key, AiFinaFederatedModule::FORBIDDEN_SECRET_KEYS, $key);
            try {
                $_ = $module->authorizeAndExecuteConnectionStatusRead(
                    app: $app,
                    ctx: $ctx,
                    pairBindings: [$this->validBinding()],
                    apiStatusFetcher: fn (): array => [
                        ...$this->validApiProbe($now, lastPos: 12),
                        'nested' => [$key => 'redacted-value'],
                    ],
                    permissionsVersion: 'rv_7',
                    nowUtc: $now,
                );
                self::fail(sprintf('Expected 422 payload_unsafe for forbidden key "%s".', $key));
            } catch (DomainProblem $problem) {
                self::assertSame(422, $problem->httpStatus(), $key);
                self::assertSame('aifina.connection_status_payload_unsafe', $problem->errorCode, $key);
                self::assertSame(0, $problem->context['effects_created'], $key);
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertMatchesConnectionStatusSchema(array $payload): void
    {
        $schemaPath = dirname(__DIR__, 5).'/contracts/crm/aifina/connection-status.v1.schema.json';
        $schemaRaw = file_get_contents($schemaPath);
        self::assertIsString($schemaRaw);

        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $canonicalizer = new JcsCanonicalizer();
        self::assertNotSame('', $canonicalizer->canonicalize($json, true));

        $validator = new Validator();
        $result = $validator->validate(
            json_decode($json, false, 64, JSON_THROW_ON_ERROR),
            json_decode($schemaRaw, false, 64, JSON_THROW_ON_ERROR),
        );
        self::assertTrue($result->isValid(), 'connection.status.v1 payload failed schema validation.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validBinding(
        string $companyId = self::COMPANY_A,
        string $installationId = self::INSTALL_ID,
        string $orgId = self::ORG_A,
        bool $mappingConfirmed = true,
        bool $ownerDecisionConfirmed = true,
    ): array {
        return [
            'company_id' => $companyId,
            'installation_id' => $installationId,
            'org_id' => $orgId,
            'environment' => 'cloud',
            'mapping_version' => 'm3',
            'mapping_confirmed' => $mappingConfirmed,
            'assignment_epoch' => 8,
            'owner_decision_confirmed' => $ownerDecisionConfirmed,
            'owner_contact' => self::OWNER_CONTACT,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validApiProbe(DateTimeImmutable $observedAt, int $lastPos, string $orgId = self::ORG_A): array
    {
        return [
            'reachable' => true,
            'observed_at' => $observedAt->format('Y-m-d\TH:i:s\Z'),
            'installation_id' => self::INSTALL_ID,
            'org_id' => $orgId,
            'mapping_version' => 'm3',
            'assignment_epoch' => 8,
            'last_reconciliation_position' => $lastPos,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validSeatSnapshot(): array
    {
        return [
            'pool_id' => 'pool_01J00000000000000000000001',
            'owner_matches' => true,
            'consistent' => true,
            'active_count' => 1,
            'expires_at' => '2027-01-31T00:00:00Z',
        ];
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function makeInstalledApp(array $manifest): InstalledApp
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC'));

        return new InstalledApp(
            id: '01960000-0000-7000-8000-00000000c69b',
            accountId: self::ACCOUNT_ID,
            appCode: AppCode::fromString(AiFinaFederatedModule::APP_CODE),
            slug: AiFinaFederatedModule::APP_SLUG,
            deliveryTier: AiFinaFederatedModule::DELIVERY_TIER,
            trustTier: AiFinaFederatedModule::TRUST_TIER,
            tariffSlot: AiFinaFederatedModule::TARIFF_SLOT,
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: '2.4.0',
            seedChecksumSha256: str_repeat('a', 64),
            manifestSnapshot: $manifest,
            installedBy: '01960000-0000-7000-8000-000000000001',
            installedAt: $now,
            updatedAt: $now,
        );
    }

    /**
     * @param list<string> $caps
     * @param list<string> $features
     * @param list<string> $assignedSlots
     */
    private function makeContext(
        string $companyId,
        array $caps = ['aifina.settings.manage'],
        array $features = ['accounting.aifina_federation.enabled'],
        array $assignedSlots = ['app:accounting'],
        bool $isOwner = false,
        int $roleEpoch = 7,
        int $appSeatEpoch = 3,
        string $slot = 'settings.module.panel',
    ): PlacementMatchContext {
        return new PlacementMatchContext(
            accountId: self::ACCOUNT_ID,
            actorUserId: self::USER_ID,
            activeCompanyId: $companyId,
            slot: $slot,
            entityRef: null,
            roleEpoch: $roleEpoch,
            appSeatEpoch: $appSeatEpoch,
            activeCapabilities: $caps,
            assignedAppSlots: $assignedSlots,
            entitledTariffSlots: ['app:accounting'],
            entitledFeatures: $features,
            isAccountOwner: $isOwner,
        );
    }
}
