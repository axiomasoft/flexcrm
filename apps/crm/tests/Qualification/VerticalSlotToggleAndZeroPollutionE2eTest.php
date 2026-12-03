<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Crm\Qualification;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Attendance\Infrastructure\Mcp\AttendanceMcpContributor;
use FlexCrm\Modules\Calendar\Infrastructure\Mcp\CalendarMcpContributor;
use FlexCrm\Modules\VerticalHost\Domain\VerticalLifecyclePhase;
use FlexCrm\Modules\VerticalHost\Domain\VerticalPurgeHoldException;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalSlotTariffMiddleware;
use FlexCrm\Modules\VerticalHost\Presentation\Http\Requests\VerticalHttpBoundary;
use FlexCrm\Verticals\Construction\Infrastructure\Mcp\ConstructionMcpContributor;
use Illuminate\Http\Request;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

require_once dirname(__DIR__, 4).'/packages/runtime/src/bootstrap.php';
require_once dirname(__DIR__, 4).'/modules/crm/Calendar/src/Infrastructure/Mcp/CalendarMcpContributor.php';
require_once dirname(__DIR__, 4).'/modules/crm/Attendance/src/Infrastructure/Mcp/AttendanceMcpContributor.php';
require_once dirname(__DIR__, 4).'/modules/verticals/Construction/src/Infrastructure/Mcp/ConstructionMcpContributor.php';
require_once dirname(__DIR__, 4).'/modules/crm/VerticalHost/src/Domain/VerticalLifecyclePhase.php';
require_once dirname(__DIR__, 4).'/modules/crm/VerticalHost/src/Domain/VerticalPurgeHoldException.php';
require_once dirname(__DIR__, 4).'/modules/crm/VerticalHost/src/Infrastructure/VerticalSlotTariffMiddleware.php';
require_once dirname(__DIR__, 4).'/modules/crm/VerticalHost/src/Presentation/Http/Requests/VerticalHttpBoundary.php';
require_once dirname(__DIR__, 4).'/modules/crm/VerticalHost/src/Presentation/Http/Resources/VerticalProblem.php';

/** Fast qualification of the slot, discovery and contract boundaries. */
final class VerticalSlotToggleAndZeroPollutionE2eTest extends TestCase
{
    private const ROOT = __DIR__.'/../../../..';
    private const FEATURES = [
        'ai.mcp.enabled', 'mcp.write.enabled', 'calendar.resource_booking', 'attendance.core.enabled',
        'construction.core.enabled', 'construction.ks_acts.enabled', 'construction.smeta_ai.enabled', 'construction.external_submit.enabled',
    ];
    private const CONSTRUCTION_PERMISSIONS = [
        'list_objects' => 'construction.object.view',
        'get_object_budget' => 'construction.estimate.view',
        'list_work_orders' => 'construction.work_order.view',
        'get_validation_report' => 'construction.estimate.view',
        'get_overbilling_headroom' => 'construction.ks_act.view',
        'search_normatives' => 'construction.estimate.view',
        'reconcile_submission' => 'construction.external.view',
        'create_request_draft' => 'construction.request.create',
        'create_work_order_draft' => 'construction.work_order.create',
        'log_work_progress' => 'construction.work.record',
        'assemble_ks2_draft' => 'construction.ks_act.create',
        'validate_estimate_421pr' => 'construction.estimate.validate',
        'propose_smeta_repair' => 'construction.estimate.validate',
        'apply_smeta_repair' => 'construction.estimate.edit',
        'approve_estimate' => 'construction.estimate.approve',
        'submit_ks_act' => 'construction.ks_act.sign',
        'submit_external_package' => 'construction.external.submit',
    ];

    public function testSlotRevocationHidesToolsEvenWithAllPermissions(): void
    {
        $attendance = new AttendanceMcpContributor();
        $construction = new ConstructionMcpContributor();
        $attendancePermissions = array_column($attendance->publication(), 'required_capability');
        $constructionPermissions = array_values(self::CONSTRUCTION_PERMISSIONS);
        $slots = [AttendanceMcpContributor::SLOT, ConstructionMcpContributor::SLOT];

        foreach ([[], $slots, []] as $active) {
            self::assertCount($active === [] ? 0 : 13, $attendance->descriptors($active, self::FEATURES, $attendancePermissions));
            foreach (['director', 'super_admin'] as $role) {
                self::assertCount($active === [] ? 0 : 17,
                    $construction->descriptors($active, self::FEATURES, $constructionPermissions, $role));
            }
        }

        self::assertSame([], $attendance->descriptors($slots, ['ai.mcp.enabled'], $attendancePermissions));
        self::assertSame([], $construction->descriptors($slots, ['ai.mcp.enabled'], $constructionPermissions, 'director'));
    }

    public function testTariffDecisionRejectsMissingSlotAndDisabledVertical(): void
    {
        $policy = VerticalSlotTariffMiddleware::slotProblem(...);
        self::assertSame([403, 'tariff_slot_disabled'], $policy(VerticalLifecyclePhase::Enabled, null, false));
        self::assertNull($policy(VerticalLifecyclePhase::Enabled, 'active', true));
        self::assertNull($policy(VerticalLifecyclePhase::SuspendedGrace, 'grace', false));
        self::assertSame([402, 'vertical_payment_required'], $policy(VerticalLifecyclePhase::SuspendedGrace, 'grace', true));
        self::assertSame([403, 'vertical_access_denied'], $policy(VerticalLifecyclePhase::DisabledReadonly, 'active', false));
        self::assertSame([410, 'vertical_purged'], $policy(VerticalLifecyclePhase::Purged, 'active', false));
    }

    public function testPurgeReportsLegalHoldAs423(): void
    {
        $response = (new VerticalHttpBoundary())->handle(Request::create('/api/v1/verticals/construction/purge', 'POST'),
            static fn () => throw new VerticalPurgeHoldException('Files reported a legal hold.'));

        self::assertSame(423, $response->getStatusCode());
        self::assertSame('vertical_legal_hold', json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR)->error_code);
    }

    public function testConstructionSetsAgreeWithAllPublishedManifests(): void
    {
        $tools = (new ConstructionMcpContributor())->publication();
        $expected = array_combine(
            array_map(static fn (string $operation): string => 'construction_'.$operation, array_keys(self::CONSTRUCTION_PERMISSIONS)),
            array_values(self::CONSTRUCTION_PERMISSIONS),
        );
        $actual = array_column($tools, 'required_capability', 'name');
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual);
        $names = array_keys($expected);

        $construction = self::read('modules/verticals/Construction/manifest.json');
        $capabilities = self::read('architecture/manifests/capabilities.json');
        $vertical = array_column($capabilities->vertical_capabilities, null, 'id')['vertical.construction'];
        foreach ([
            $construction->mcp_tools, $vertical->mcp_tools,
            ...array_map(static fn (stdClass $entry): array => $entry->mcp_tools,
                [...self::read('contracts/crm/vertical-manifest.schema.json')->examples,
                    ...self::read('contracts/_shared/vertical-manifest.schema.json')->examples]),
        ] as $published) {
            sort($published);
            self::assertSame($names, $published);
        }

        foreach ($tools as $tool) {
            self::assertContains($tool->required_capability, $construction->permissions);
            self::assertContains($tool->tariff_feature, $construction->feature_flags);
        }

        $publishedMcp = array_column($capabilities->mcp_capabilities->modules, null, 'module')['construction']->tools;
        sort($publishedMcp);
        self::assertSame($names, $publishedMcp);
    }

    public function testWave15ContractsHaveCanonicalNamesAndHashesInTheFrozenCatalog(): void
    {
        $tools = [
            ...(new CalendarMcpContributor())->publication(),
            ...(new AttendanceMcpContributor())->publication(),
            ...(new ConstructionMcpContributor())->publication(),
        ];
        $frozen = self::read('contracts/api/v1/mcp-catalog.generated.json')->tools;
        $exports = array_column($frozen, null, 'name');
        $exportedWave15 = array_filter(array_keys($exports), static fn (string $tool): bool =>
            preg_match('/\A(?:calendar|attendance|construction)_/', $tool) === 1);
        self::assertCount(42, $tools);
        self::assertCount(count($frozen), $exports);
        self::assertEqualsCanonicalizing(array_column($tools, 'name'), array_values($exportedWave15));

        $validator = new Validator();
        $schema = self::schema();
        foreach ($tools as $tool) {
            self::assertMatchesRegularExpression('/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/', $tool->name);
            self::assertSame($tool->name, $tool->wire_name);
            self::assertSame($jcs->canonicalize(json_encode($tool, JSON_THROW_ON_ERROR), true),
                $jcs->canonicalize(json_encode($exports[$tool->name], JSON_THROW_ON_ERROR), true), $tool->name);
            $unhashed = clone $tool;
            unset($unhashed->contract_hash);
            self::assertSame('sha-256:'.hash('sha256', $jcs->canonicalize(json_encode($unhashed, JSON_THROW_ON_ERROR), true)),
                $tool->contract_hash, $tool->name);
            self::assertTrue($validator->validate($tool, $schema)->isValid(), $tool->name);
        }
    }

    public function testCalendarAndAttendancePublishOnlyTheSpecifiedSelfServiceExceptions(): void
    {
        $calendar = (new CalendarMcpContributor())->publication();
        $attendance = (new AttendanceMcpContributor())->publication();
        self::assertEqualsCanonicalizing([
            'calendar_get_free_busy', 'calendar_list_events', 'calendar_list_resources', 'calendar_list_calendars', 'calendar_list_booking_slots',
            'calendar_create_event', 'calendar_update_event', 'calendar_cancel_event', 'calendar_book_resource', 'calendar_release_resource_booking',
            'calendar_respond_rsvp', 'calendar_share_calendar',
        ], array_column($calendar, 'name'));
        self::assertEqualsCanonicalizing([
            'attendance_get_my_timesheet', 'attendance_get_team_availability', 'attendance_list_work_schedules', 'attendance_list_pending_confirmations',
            'attendance_start_work_day', 'attendance_pause_work_day', 'attendance_stop_work_day', 'attendance_request_absence', 'attendance_request_correction',
            'attendance_confirm_day_session', 'attendance_approve_correction', 'attendance_approve_absence', 'attendance_export_t13',
        ], array_column($attendance, 'name'));
        $selfService = array_filter([...$calendar, ...$attendance], static fn (stdClass $tool): bool =>
            $tool->risk_class !== 'read' && !$tool->requires_confirmation);
        self::assertEqualsCanonicalizing([
            'calendar_respond_rsvp', 'attendance_start_work_day', 'attendance_pause_work_day', 'attendance_stop_work_day',
        ], array_column($selfService, 'name'));
    }

    public function testTeamAvailabilityOutputAcceptsOnlyAggregateCounts(): void
    {
        $tools = array_column((new AttendanceMcpContributor())->publication(), null, 'name');
        $schema = $tools['attendance_get_team_availability']->output_schema;
        $validator = new Validator();
        $result = (object) ['date' => '2027-01-15', 'counts' => (object) ['available' => 3, 'unavailable' => 1, 'unknown' => 0]];
        self::assertTrue($validator->validate($result, $schema)->isValid());
        $result->counts->diagnosis = 'private';
        self::assertFalse($validator->validate($result, $schema)->isValid());
    }

    #[DataProvider('invalidNestedFields')]
    public function testDescriptorSchemaRejectsNestedBoundaryFieldsAndFloats(string $field, string $type): void
    {
        $tools = array_column((new ConstructionMcpContributor())->publication(), null, 'name');
        $tool = $tools['construction_assemble_ks2_draft'];
        $tool->input_schema->properties->lines->items->properties->{$field} = (object) ['type' => $type];
        self::assertFalse((new Validator())->validate($tool, self::schema())->isValid());
    }

    public static function invalidNestedFields(): iterable
    {
        foreach (['TeNaNt_Id', 'AccountID', 'CompanyId', 'ActorID', 'Active_Role_ID', 'Scope', 'GRANTS', 'HostScopeHash'] as $field) {
            yield $field => [$field, 'string'];
        }
        yield 'float' => ['unit_price_minor', 'number'];
    }

    public function testSubcontractorCannotDiscoverBudgetOrMutationToolsEvenWithAnOverbroadGrant(): void
    {
        $construction = new ConstructionMcpContributor();
        $visible = $construction->descriptors([ConstructionMcpContributor::SLOT], self::FEATURES,
            array_values(self::CONSTRUCTION_PERMISSIONS), 'cns_subcontractor_viewer');
        self::assertSame(['construction_list_objects', 'construction_list_work_orders'], array_column($visible, 'name'));
    }

    public function testEgressRequiresExactPermissionWriteAndEntitlementAndPublishesTheWireGuards(): void
    {
        $contributor = new ConstructionMcpContributor();
        $slots = [ConstructionMcpContributor::SLOT];
        $permission = ['construction.external.submit'];
        foreach (['construction.external_submit.enabled', 'mcp.write.enabled'] as $missing) {
            self::assertSame([], $contributor->descriptors($slots, array_diff(self::FEATURES, [$missing]), $permission, 'director'));
        }
        self::assertSame([], $contributor->descriptors($slots, self::FEATURES, ['ai.*', 'construction.*'], 'director'));
        [$tool] = $contributor->descriptors($slots, self::FEATURES, $permission, 'director');
        self::assertSame('external_egress', $tool->risk_class);
        self::assertTrue($tool->requires_confirmation);
        self::assertSame(300, $tool->confirmation_ttl_seconds);
        self::assertTrue($tool->idempotency_required);
        self::assertTrue($tool->annotations->openWorldHint);
        $wireOperations = self::read('contracts/ai/proxyma-wire.json')->{'x-operations'};
        $guard = $wireOperations->{'ai.proxyma.execute_submission'}->{'x-authorization'};
        self::assertSame($contributor->quotas()[$tool->name], $guard->quotaKey);
        self::assertSame($tool->tariff_feature, $guard->feature);
        self::assertSame($tool->required_capability, $guard->permission);
        self::assertSame($tool->confirmation_ttl_seconds, $guard->confirmationTtlSeconds);
        self::assertSame('ai_pxm.claim_send_locked_v1', $guard->jointClaim);
        self::assertSame(['FIDES P-T', 'FIDES P-F'], $guard->egressPolicy);
        self::assertSame('detached client UKЭP .sig', $guard->signature);
        self::assertSame('unknown_reconcile', $guard->onUncertainSend);

        $metering = $wireOperations->{'ai.construction_ai.analyze_smeta_421pr'}->{'x-entitlement'};
        self::assertSame('construction.smeta_ai.enabled', $metering->feature);
        self::assertSame($contributor->quotas()['construction_validate_estimate_421pr'], $metering->quotaKey);
    }

    private static function schema(): stdClass
    {
        $schema = self::read('plan/examples/contracts/mcp-tool-descriptor.schema.json');
        $schema->properties->name->pattern = '^(?!mcp__)[a-z][a-z0-9_]{2,63}$';
        $schema->properties->wire_name->pattern = '^(?!mcp__)[a-z][a-z0-9_]{2,63}$';
        $schema->properties->{'x-flexcrm-logical-tool'} = (object) ['type' => 'string', 'maxLength' => 64];

        return $schema;
    }

    private static function read(string $path): mixed
    {
        return json_decode(file_get_contents(self::ROOT.'/'.$path), flags: JSON_THROW_ON_ERROR);
    }
}
