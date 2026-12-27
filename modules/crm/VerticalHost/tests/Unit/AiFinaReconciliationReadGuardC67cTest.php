<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * C67c regression tests for `aifina_company_reconciliation_tab` read registration and
 * fail-closed authorization under `aifina.reconciliation.read` (`Z307`, `Z311`).
 *
 * Explicit stub notice: upstream `aifina` `reconciliation.comparison.v1` responses (`C67b`)
 * are simulated via `$comparisonFetcher` closures for isolated VerticalHost verification.
 */
final class AiFinaReconciliationReadGuardC67cTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_A = '01960000-0000-7000-8000-000000000201';
    private const string COMPANY_B = '01960000-0000-7000-8000-000000000202';
    private const string USER_ID = '01960000-0000-7000-8000-000000000777';
    private const string ORG_ID = 'org_01J00000000000000000000001';
    private const string PARTY_ID = 'pty_01J00000000000000000000001';
    private const string CONTRACT_ID = 'ctr_01J00000000000000000000001';

    #[Test]
    public function registersReconciliationReadUnderSeparateCapabilityWithoutFallback(): void
    {
        $spec = AiFinaFederatedModule::reconciliationComparisonReadSpec();

        self::assertSame('aifina_company_reconciliation_tab', $spec['placement_code']);
        self::assertSame('reconciliation.comparison.v1', $spec['contract_version']);
        self::assertSame('GET', $spec['method']);
        self::assertSame('/federated/v1/reconciliation/compare', $spec['path']);
        self::assertSame('entity.card.tab', $spec['slot']);
        self::assertSame('sales.company', $spec['target_entity_type']);
        self::assertSame('aifina.reconciliation.read', $spec['required_capability']);
        self::assertTrue($spec['required_app_seat']);
        self::assertSame('accounting.aifina_federation.enabled', $spec['min_tariff_feature']);
        self::assertSame('RSBU', $spec['book_code']);
        self::assertSame('OUR_MINUS_COUNTERPARTY', $spec['sign_rule']);
        self::assertTrue($spec['read_only']);
        self::assertFalse($spec['fallback_allowed']);
        self::assertSame('reports.reconciliation.v1', $spec['rollback_supported_to']);

        // F1 remains strictly closed for reconciliation tab.
        self::assertNotContains(
            'aifina_company_reconciliation_tab',
            AiFinaFederatedModule::F1_ENABLED_PLACEMENT_CODES,
        );
    }

    #[Test]
    public function z307AllowsAuthorizedPairAndPeriodAndRejectsFallbackEntityTypes(): void
    {
        $module = new AiFinaFederatedModule();
        $app = $this->makeInstalledApp($module->readManifestJson());
        $ctx = $this->makeContext(
            companyId: self::COMPANY_A,
            caps: ['aifina.ledger.read', 'aifina.reconciliation.read'],
            features: ['accounting.aifina_federation.enabled'],
            roleEpoch: 7,
        );

        $authorized = $module->resolveCompanyReconciliationRead(
            app: $app,
            ctx: $ctx,
            companyRef: 'sales.company:'.self::COMPANY_A,
            periodStart: '2026-12-01',
            periodEnd: '2026-12-31',
            timeZone: 'Europe/Moscow',
            currency: 'RUB',
            resolvedPair: $this->validPair(),
            permissionsVersion: 'rv_7',
        );

        self::assertTrue($authorized['authorized']);
        self::assertSame('aifina_company_reconciliation_tab', $authorized['placement_code']);
        self::assertSame('aifina.reconciliation.read', $authorized['required_capability']);
        self::assertSame('rv_7', $authorized['permissions_version']);
        self::assertSame('2026-12-01', $authorized['period_start']);
        self::assertSame('2026-12-31', $authorized['period_end']);
        self::assertSame('Europe/Moscow', $authorized['time_zone']);
        self::assertSame('RUB', $authorized['currency']);
        self::assertFalse($authorized['fallback_used']);
        self::assertSame(0, $authorized['effects_created']);

        // Explicit stub for upstream Aifina C67b reconciliation.comparison.v1 response.
        $result = $module->authorizeAndExecuteReconciliationRead(
            app: $app,
            ctx: $ctx,
            companyRef: 'sales.company:'.self::COMPANY_A,
            periodStart: '2026-12-01',
            periodEnd: '2026-12-31',
            timeZone: 'Europe/Moscow',
            currency: 'RUB',
            resolvedPair: $this->validPair(),
            comparisonFetcher: fn (array $req): array => $this->stubZ307ComparisonResponse($req),
            permissionsVersion: 'rv_7',
        );

        self::assertSame('COMPARED_WITH_DISCREPANCIES', $result['comparisonStatus']);
        self::assertSame('184', $result['rows'][1]['basisNumber']);
        self::assertSame('250000', $result['rows'][1]['ourAmount']['minor']);
        self::assertSame('249999', $result['rows'][1]['counterpartyAmount']['minor']);
        self::assertSame('1', $result['rows'][1]['discrepancy']['minor']);
        self::assertSame(0, $result['effectsCount']);

        // Reject fallback link types (sales.deal, construction.ks2_act) with zero fallback.
        foreach (['sales.deal:'.self::COMPANY_A, 'construction.ks2_act:'.self::COMPANY_A] as $wrongRef) {
            try {
                $_ = $module->resolveCompanyReconciliationRead(
                    app: $app,
                    ctx: $ctx,
                    companyRef: $wrongRef,
                    periodStart: '2026-12-01',
                    periodEnd: '2026-12-31',
                    timeZone: 'Europe/Moscow',
                    currency: 'RUB',
                    resolvedPair: $this->validPair(),
                    permissionsVersion: 'rv_7',
                );
                self::fail(sprintf('Expected wrong entityRef %s to be rejected.', $wrongRef));
            } catch (DomainProblem $e) {
                self::assertSame('aifina.reconciliation_entity_type_invalid', $e->errorCode);
                self::assertSame(422, $e->httpStatus());
                self::assertTrue($e->context['rows_hidden']);
                self::assertFalse($e->context['fallback_used']);
                self::assertSame(0, $e->context['effects_created']);
            }
        }
    }

    #[Test]
    public function revokingReconciliationReadWhileKeepingLedgerReadClosesTabAndDirectRequestWithoutAffectingBalance(): void
    {
        $module = new AiFinaFederatedModule();
        $app = $this->makeInstalledApp($module->readManifestJson());

        // Keep aifina.ledger.read, revoke aifina.reconciliation.read (rights version rv_8 / epoch 8).
        $ledgerOnlyCtx = $this->makeContext(
            companyId: self::COMPANY_A,
            caps: ['aifina.ledger.read'],
            features: ['accounting.aifina_federation.enabled'],
            roleEpoch: 8,
        );

        // Balance/deal/nav entries using aifina.ledger.read remain open.
        $enabledAll = [
            'aifina_main_nav',
            'aifina_counterparty_balance_widget',
            'aifina_company_reconciliation_tab',
            'aifina_deal_postings_tab',
            'aifina_ks2_accounting_tab',
            'aifina_settings_panel',
        ];
        $visible = $module->resolveInstalledPlacements(
            app: $app,
            ctx: $ledgerOnlyCtx,
            f1ReadOnlyProfile: false,
            enabledPlacementCodes: $enabledAll,
        );
        $visibleIds = array_map(static fn ($p): string => $p->placementId, $visible);
        self::assertContains('aifina_counterparty_balance_widget', $visibleIds);
        self::assertContains('aifina_deal_postings_tab', $visibleIds);
        self::assertContains('aifina_main_nav', $visibleIds);
        self::assertNotContains('aifina_company_reconciliation_tab', $visibleIds);

        // Direct replay of the previous reconciliation request MUST fail closed before calling upstream.
        $fetcherCalls = 0;
        try {
            $_ = $module->authorizeAndExecuteReconciliationRead(
                app: $app,
                ctx: $ledgerOnlyCtx,
                companyRef: 'sales.company:'.self::COMPANY_A,
                periodStart: '2026-12-01',
                periodEnd: '2026-12-31',
                timeZone: 'Europe/Moscow',
                currency: 'RUB',
                resolvedPair: $this->validPair(),
                comparisonFetcher: function () use (&$fetcherCalls): array {
                    $fetcherCalls++;

                    return [];
                },
                permissionsVersion: 'rv_8',
            );
            self::fail('Expected direct request without aifina.reconciliation.read to fail closed.');
        } catch (DomainProblem $e) {
            self::assertSame('aifina.reconciliation_access_denied', $e->errorCode);
            self::assertSame('aifina.reconciliation.access_denied', $e->context['contract_code']);
            self::assertSame(403, $e->httpStatus());
            self::assertSame('rv_8', $e->context['permissions_version']);
            self::assertSame(8, $e->context['policy_epoch']);
            self::assertTrue($e->context['period_hidden']);
            self::assertTrue($e->context['rows_hidden']);
            self::assertSame('sales.company:'.self::COMPANY_A, $e->context['return_entity_ref']);
            self::assertSame('contact_admin', $e->context['recovery_action']);
            self::assertFalse($e->context['fallback_used']);
            self::assertSame(0, $e->context['effects_created']);
            self::assertSame(0, $fetcherCalls);
        }
    }

    #[Test]
    public function z307MissingOrAmbiguousPairReturns409AndRecoveryWorksAfterRestoringPairAndRegrant(): void
    {
        $module = new AiFinaFederatedModule();
        $app = $this->makeInstalledApp($module->readManifestJson());
        $ctx = $this->makeContext(
            companyId: self::COMPANY_A,
            caps: ['aifina.ledger.read', 'aifina.reconciliation.read'],
            features: ['accounting.aifina_federation.enabled'],
            roleEpoch: 7,
        );

        foreach ([null, [...$this->validPair(), 'pair_count' => 2]] as $badPair) {
            try {
                $_ = $module->resolveCompanyReconciliationRead(
                    app: $app,
                    ctx: $ctx,
                    companyRef: 'sales.company:'.self::COMPANY_A,
                    periodStart: '2026-12-01',
                    periodEnd: '2026-12-31',
                    timeZone: 'Europe/Moscow',
                    currency: 'RUB',
                    resolvedPair: $badPair,
                    permissionsVersion: 'rv_7',
                );
                self::fail('Expected missing or ambiguous pair link to return 409.');
            } catch (DomainProblem $e) {
                self::assertSame('aifina.reconciliation_pair_link_missing', $e->errorCode);
                self::assertSame('aifina.reconciliation.pair_link_missing', $e->context['contract_code']);
                self::assertSame(409, $e->httpStatus());
                self::assertFalse($e->context['period_hidden']);
                self::assertTrue($e->context['rows_hidden']);
                self::assertSame('setup_or_contact_admin', $e->context['recovery_action']);
                self::assertSame(0, $e->context['effects_created']);
            }
        }

        // Restoring the pair and re-selecting period succeeds cleanly.
        $recovered = $module->authorizeAndExecuteReconciliationRead(
            app: $app,
            ctx: $ctx,
            companyRef: 'sales.company:'.self::COMPANY_A,
            periodStart: '2026-12-01',
            periodEnd: '2026-12-31',
            timeZone: 'Europe/Moscow',
            currency: 'RUB',
            resolvedPair: $this->validPair(),
            comparisonFetcher: fn (array $req): array => $this->stubZ307ComparisonResponse($req),
            permissionsVersion: 'rv_9',
        );
        self::assertSame('1', $recovered['rows'][1]['discrepancy']['minor']);
        self::assertSame(0, $recovered['effectsCount']);
    }

    #[Test]
    public function z311ClosesDelayedResponseOnFeatureSeatCompanyToggleVersionOrRoleRevocation(): void
    {
        $module = new AiFinaFederatedModule();
        $app = $this->makeInstalledApp($module->readManifestJson());
        $initialCtx = $this->makeContext(
            companyId: self::COMPANY_A,
            caps: ['aifina.ledger.read', 'aifina.reconciliation.read'],
            features: ['accounting.aifina_federation.enabled'],
            roleEpoch: 7,
        );

        $revocationCases = [
            'feature_removed' => [
                'app' => $app,
                'context' => $this->makeContext(self::COMPANY_A, ['aifina.ledger.read', 'aifina.reconciliation.read'], [], roleEpoch: 8),
                'resolved_pair' => $this->validPair(),
                'expected_status' => 403,
            ],
            'seat_removed_even_for_owner' => [
                'app' => $app,
                'context' => $this->makeContext(self::COMPANY_A, ['aifina.ledger.read', 'aifina.reconciliation.read'], ['accounting.aifina_federation.enabled'], ['plan:base'], true, roleEpoch: 8),
                'resolved_pair' => $this->validPair(),
                'expected_status' => 403,
            ],
            'reconciliation_cap_revoked' => [
                'app' => $app,
                'context' => $this->makeContext(self::COMPANY_A, ['aifina.ledger.read'], ['accounting.aifina_federation.enabled'], roleEpoch: 8),
                'resolved_pair' => $this->validPair(),
                'expected_status' => 403,
            ],
            'company_switched' => [
                'app' => $app,
                'context' => $this->makeContext(self::COMPANY_B, ['aifina.ledger.read', 'aifina.reconciliation.read'], ['accounting.aifina_federation.enabled'], roleEpoch: 8),
                'resolved_pair' => $this->validPair(),
                'expected_status' => 403,
            ],
            'placement_disabled_for_company' => [
                'app' => $app,
                'context' => $initialCtx,
                'resolved_pair' => $this->validPair(),
                'disabled_placements_by_company' => [self::COMPANY_A => ['aifina_company_reconciliation_tab']],
                'expected_status' => 403,
            ],
            'adapter_version_changed' => [
                'app' => $app,
                'context' => $initialCtx,
                'resolved_pair' => $this->validPair(),
                'adapter_version' => 'v2',
                'expected_status' => 403,
            ],
            'f1_profile_enabled' => [
                'app' => $app,
                'context' => $initialCtx,
                'resolved_pair' => $this->validPair(),
                'f1_read_only_profile' => true,
                'expected_status' => 403,
            ],
            'pair_link_removed_midflight' => [
                'app' => $app,
                'context' => $initialCtx,
                'resolved_pair' => null,
                'expected_status' => 409,
            ],
        ];

        foreach ($revocationCases as $label => $postState) {
            $expectedStatus = $postState['expected_status'];
            unset($postState['expected_status']);
            $postState['permissions_version'] = 'rv_8';

            try {
                $_ = $module->authorizeAndExecuteReconciliationRead(
                    app: $app,
                    ctx: $initialCtx,
                    companyRef: 'sales.company:'.self::COMPANY_A,
                    periodStart: '2026-12-01',
                    periodEnd: '2026-12-31',
                    timeZone: 'Europe/Moscow',
                    currency: 'RUB',
                    resolvedPair: $this->validPair(),
                    comparisonFetcher: fn (array $req): array => $this->stubZ307ComparisonResponse($req),
                    postFlightStateProvider: static fn (): array => $postState,
                    permissionsVersion: 'rv_7',
                );
                self::fail(sprintf('Case "%s" should have discarded delayed response.', $label));
            } catch (DomainProblem $e) {
                self::assertSame($expectedStatus, $e->httpStatus(), "Case $label status mismatch");
                self::assertSame('rv_8', $e->context['permissions_version'], "Case $label permissions_version mismatch");
                self::assertTrue($e->context['rows_hidden'], "Case $label rows_hidden must be true");
                self::assertSame(0, $e->context['effects_created'], "Case $label effects must be 0");
                if ($expectedStatus === 403) {
                    self::assertTrue($e->context['period_hidden'], "Case $label period_hidden must be true");
                }
            }
        }

        // Disabling reconciliation tab in Company A must NOT disable it in Company B or disable deal tab in A.
        $disabledMap = [self::COMPANY_A => ['aifina_company_reconciliation_tab']];
        $companyBCtx = $this->makeContext(
            companyId: self::COMPANY_B,
            caps: ['aifina.ledger.read', 'aifina.reconciliation.read'],
            features: ['accounting.aifina_federation.enabled'],
            roleEpoch: 8,
        );
        $bAuthorized = $module->resolveCompanyReconciliationRead(
            app: $app,
            ctx: $companyBCtx,
            companyRef: 'sales.company:'.self::COMPANY_B,
            periodStart: '2026-12-01',
            periodEnd: '2026-12-31',
            timeZone: 'Europe/Moscow',
            currency: 'RUB',
            resolvedPair: $this->validPair(),
            disabledPlacementsByCompany: $disabledMap,
        );
        self::assertTrue($bAuthorized['authorized']);
    }

    #[Test]
    public function rejectsInvalidDiscrepancySignFabricatedZeroTotalsAndCurrencyMismatch(): void
    {
        $module = new AiFinaFederatedModule();
        $app = $this->makeInstalledApp($module->readManifestJson());
        $ctx = $this->makeContext(
            companyId: self::COMPANY_A,
            caps: ['aifina.reconciliation.read'],
            features: ['accounting.aifina_federation.enabled'],
            roleEpoch: 7,
        );

        // Wrong sign: 250000 - 249999 must be 1, not -1.
        try {
            $_ = $module->authorizeAndExecuteReconciliationRead(
                app: $app,
                ctx: $ctx,
                companyRef: 'sales.company:'.self::COMPANY_A,
                periodStart: '2026-12-01',
                periodEnd: '2026-12-31',
                timeZone: 'Europe/Moscow',
                currency: 'RUB',
                resolvedPair: $this->validPair(),
                comparisonFetcher: function (array $req): array {
                    $r = $this->stubZ307ComparisonResponse($req);
                    $r['rows'][1]['discrepancy']['minor'] = '-1';

                    return $r;
                },
            );
            self::fail('Expected wrong discrepancy sign to be rejected.');
        } catch (DomainProblem $e) {
            self::assertSame('aifina.reconciliation_contract_invalid', $e->errorCode);
            self::assertSame(422, $e->httpStatus());
        }

        // Fabricated zero totals when counterpartySource is null must be rejected.
        try {
            $_ = $module->authorizeAndExecuteReconciliationRead(
                app: $app,
                ctx: $ctx,
                companyRef: 'sales.company:'.self::COMPANY_A,
                periodStart: '2026-12-01',
                periodEnd: '2026-12-31',
                timeZone: 'Europe/Moscow',
                currency: 'RUB',
                resolvedPair: $this->validPair(),
                comparisonFetcher: function (array $req): array {
                    $r = $this->stubZ307ComparisonResponse($req);
                    $r['comparisonStatus'] = 'NO_COUNTERPARTY_DATA';
                    $r['counterpartySource'] = null;
                    $r['rows'] = [];
                    $r['displayMessage'] = AiFinaFederatedModule::RECONCILIATION_NO_COUNTERPARTY_MESSAGE;

                    return $r;
                },
            );
            self::fail('Expected fabricated totals on NO_COUNTERPARTY_DATA to be rejected.');
        } catch (DomainProblem $e) {
            self::assertSame('aifina.reconciliation_contract_invalid', $e->errorCode);
            self::assertSame(422, $e->httpStatus());
        }

        // Valid NO_COUNTERPARTY_DATA succeeds with null totals and empty rows.
        $noCounterparty = $module->authorizeAndExecuteReconciliationRead(
            app: $app,
            ctx: $ctx,
            companyRef: 'sales.company:'.self::COMPANY_A,
            periodStart: '2026-12-01',
            periodEnd: '2026-12-31',
            timeZone: 'Europe/Moscow',
            currency: 'RUB',
            resolvedPair: $this->validPair(),
            comparisonFetcher: function (array $req): array {
                $r = $this->stubZ307ComparisonResponse($req);
                $r['comparisonStatus'] = 'NO_COUNTERPARTY_DATA';
                $r['counterpartySource'] = null;
                $r['rows'] = [];
                $r['totals'] = null;
                $r['displayMessage'] = AiFinaFederatedModule::RECONCILIATION_NO_COUNTERPARTY_MESSAGE;

                return $r;
            },
        );
        self::assertSame('NO_COUNTERPARTY_DATA', $noCounterparty['comparisonStatus']);
        self::assertNull($noCounterparty['totals']);
        self::assertSame([], $noCounterparty['rows']);

        // Currency mismatch (EUR in response for RUB filter) must be rejected.
        try {
            $_ = $module->authorizeAndExecuteReconciliationRead(
                app: $app,
                ctx: $ctx,
                companyRef: 'sales.company:'.self::COMPANY_A,
                periodStart: '2026-12-01',
                periodEnd: '2026-12-31',
                timeZone: 'Europe/Moscow',
                currency: 'RUB',
                resolvedPair: $this->validPair(),
                comparisonFetcher: function (array $req): array {
                    $r = $this->stubZ307ComparisonResponse($req);
                    $r['rows'][1]['counterpartyAmount']['currency'] = 'EUR';

                    return $r;
                },
            );
            self::fail('Expected currency mismatch to be rejected.');
        } catch (DomainProblem $e) {
            self::assertSame('aifina.reconciliation_currency_mismatch', $e->errorCode);
            self::assertSame('aifina.reconciliation.currency_mismatch', $e->context['contract_code']);
            self::assertSame(422, $e->httpStatus());
        }
    }

    /**
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    private function stubZ307ComparisonResponse(array $req): array
    {
        return [
            'contractVersion' => 'reconciliation.comparison.v1',
            'kind' => 'comparison',
            'orgId' => $req['org_id'],
            'companyRef' => $req['company_id'],
            'partyId' => $req['party_id'],
            'contractId' => $req['contract_id'],
            'bookCode' => 'RSBU',
            'periodStart' => $req['period_start'],
            'periodEnd' => $req['period_end'],
            'timeZone' => $req['time_zone'],
            'currency' => $req['currency'],
            'signRule' => 'OUR_MINUS_COUNTERPARTY',
            'comparisonStatus' => 'COMPARED_WITH_DISCREPANCIES',
            'requiredCapability' => 'aifina.reconciliation.read',
            'rightsVersion' => $req['permissions_version'],
            'policyEpoch' => $req['policy_epoch'],
            'ourSource' => [
                'sourceId' => 'aifina-rsbu-r12',
                'owner' => 'aifina-store-pg/settlement',
                'sourceKind' => 'aifina.settlement.rsbu',
                'sourceVersion' => 'r12',
                'capturedAtUtc' => '2026-12-16T12:00:00Z',
                'verified' => true,
                'pinnedWatermark' => 'wm_2026_12_r12',
            ],
            'counterpartySource' => [
                'sourceId' => 'cp-act-501-2026-12',
                'owner' => 'counterparty-edo-confirmed',
                'sourceKind' => 'counterparty.confirmed_act_501',
                'sourceVersion' => 'cp_v2',
                'capturedAtUtc' => '2026-12-16T12:05:00Z',
                'verified' => true,
                'pinnedWatermark' => 'cp_wm_2026_12',
            ],
            'rows' => [
                [
                    'rowKey' => self::ORG_ID.'|'.self::PARTY_ID.'|'.self::CONTRACT_ID.'|doc_01J9Z8K4M2N6P8Q0R2S4T6V183|RUB',
                    'basisDocumentId' => 'doc_01J9Z8K4M2N6P8Q0R2S4T6V183',
                    'basisNumber' => '183',
                    'occurredOn' => '2026-12-10',
                    'entryId' => 'jrn_01J9Z8K4M2N6P8Q0R2S4T6V183',
                    'currency' => 'RUB',
                    'ourAmount' => ['minor' => '300000', 'currency' => 'RUB'],
                    'counterpartyAmount' => ['minor' => '300000', 'currency' => 'RUB'],
                    'discrepancy' => ['minor' => '0', 'currency' => 'RUB'],
                    'signRule' => 'OUR_MINUS_COUNTERPARTY',
                ],
                [
                    'rowKey' => self::ORG_ID.'|'.self::PARTY_ID.'|'.self::CONTRACT_ID.'|doc_01J9Z8K4M2N6P8Q0R2S4T6V184|RUB',
                    'basisDocumentId' => 'doc_01J9Z8K4M2N6P8Q0R2S4T6V184',
                    'basisNumber' => '184',
                    'occurredOn' => '2026-12-12',
                    'entryId' => 'jrn_01J9Z8K4M2N6P8Q0R2S4T6V184',
                    'currency' => 'RUB',
                    'ourAmount' => ['minor' => '250000', 'currency' => 'RUB'],
                    'counterpartyAmount' => ['minor' => '249999', 'currency' => 'RUB'],
                    'discrepancy' => ['minor' => '1', 'currency' => 'RUB'],
                    'signRule' => 'OUR_MINUS_COUNTERPARTY',
                ],
            ],
            'totals' => [
                'ourClosing' => ['minor' => '550000', 'currency' => 'RUB'],
                'counterpartyClosing' => ['minor' => '549999', 'currency' => 'RUB'],
                'totalDiscrepancy' => ['minor' => '1', 'currency' => 'RUB'],
            ],
            'displayMessage' => null,
            'effectsCount' => 0,
            'rollbackSupportedTo' => 'reports.reconciliation.v1',
        ];
    }

    /**
     * @return array{org_id: string, party_id: string, contract_id: string, pair_count: int, book_code: string}
     */
    private function validPair(): array
    {
        return [
            'org_id' => self::ORG_ID,
            'party_id' => self::PARTY_ID,
            'contract_id' => self::CONTRACT_ID,
            'pair_count' => 1,
            'book_code' => 'RSBU',
        ];
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function makeInstalledApp(array $manifest): InstalledApp
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC'));

        return new InstalledApp(
            id: '01960000-0000-7000-8000-00000000cc01',
            accountId: self::ACCOUNT_ID,
            appCode: AppCode::fromString('axiomasoft.aifina'),
            slug: 'aifina',
            deliveryTier: 'external_app',
            trustTier: 'first_party_sibling',
            tariffSlot: 'app:accounting',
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
        array $caps,
        array $features,
        array $assignedSlots = ['plan:base', 'app:accounting'],
        bool $isAccountOwner = false,
        int $roleEpoch = 1,
    ): PlacementMatchContext {
        return new PlacementMatchContext(
            accountId: self::ACCOUNT_ID,
            actorUserId: self::USER_ID,
            activeCompanyId: $companyId,
            slot: '*',
            entityRef: null,
            roleEpoch: $roleEpoch,
            appSeatEpoch: 1,
            activeCapabilities: $caps,
            assignedAppSlots: $assignedSlots,
            entitledTariffSlots: ['plan:base', 'app:accounting'],
            entitledFeatures: $features,
            isAccountOwner: $isAccountOwner,
        );
    }
}
