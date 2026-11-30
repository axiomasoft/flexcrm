<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Entitlements;

use DateTimeImmutable;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder;
use FlexCrm\Modules\Entitlements\Contracts\EntitlementReader;
use FlexCrm\Modules\Entitlements\Domain\Limit;
use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmBillingRouteSupport;
use Illuminate\Config\Repository;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/TarifflerSchemaAndS21Test.php';
$entitlements = dirname(__DIR__, 5).'/modules/control-plane/Entitlements/src';
require_once $entitlements.'/Domain/CatalogVersion.php';
require_once $entitlements.'/Domain/Limit.php';
require_once $entitlements.'/Domain/TariffCatalog.php';

final class TariffCatalogSlotsAndOverridesTest extends TestCase
{
    public function test_unit_catalog_has_exact_limits_and_canonical_flex2_keys(): void
    {
        $json = file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/tariff-catalog.json');
        self::assertIsString($json);
        $catalogData = json_decode((new JcsCanonicalizer())->canonicalize($json, zeroFloat: true), true, flags: JSON_THROW_ON_ERROR);
        $catalog = new TariffCatalog($catalogData);
        self::assertCount(23, $catalogData['flex2_keys']);
        self::assertCount(16, $catalog->versions);
        self::assertCount(3, $catalog->verticals());
        self::assertSame('base:plan', $catalog->slotKey('plan'));
        self::assertSame('attendance.work_schedules.max', $catalog->featureKey('att.work_schedules_max'));
        self::assertSame('ai.agents.max', $catalog->featureKey('ai.agents_max'));
        self::assertSame('solo', $catalog->versions['smb_pro']->baseCode);
        self::assertSame('smb_pro', $catalog->versions['enterprise']->baseCode);
        self::assertSame('1000', $catalog->versions['solo']->terms['crm.deals.max']);
        self::assertNull($catalog->versions['enterprise']->terms['crm.deals.max']);
        self::assertSame('ai.agents.extra', $catalog->addOnFor('ai.agents.max')['key']);
    }

    public function test_unit_precision_and_invalid_limit_inputs(): void
    {
        self::assertSame('9007199254740995', Limit::combine('9007199254740993', '2', 'sum'));
        self::assertSame('1825', Limit::combine('90', '1825', 'max'));
        self::assertNull(Limit::combine(null, '1', 'sum'));
        foreach ([1.0, 1, '-1', '1e2', '01', '1.0', str_repeat('9', 39)] as $invalid) {
            try {
                Limit::decimal($invalid);
                self::fail('Invalid limit was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        Limit::combine(str_repeat('9', 38), '1', 'sum');
    }

    public function test_unit_route_support_pins_the_complete_selector_and_expiry(): void
    {
        require_once dirname(__DIR__, 5).'/modules/control-plane/Entitlements/src/Infrastructure/Tariffler/FlexCrmBillingRouteSupport.php';
        $basis = new \Tariffler\Core\Data\Ref('flexcrm', 'billing_basis', 'basis-1');
        $price = new \Tariffler\Core\Data\Ref('flexcrm', 'price', 'price-1');
        $selector = [['flexcrm', 'billing_basis', 'basis-1'], 'tokens/2', 'token', ['flexcrm', 'price', 'price-1']];
        $route = [
            'selector' => $selector, 'version' => 'v2', 'valid_until' => '2099-12-31T00:00:00Z',
            'commercial_mapping' => ['mappingRef' => 'map-1', 'unitPriceMinor' => '9007199254740993'],
        ];
        $config = new Repository(['tariffler' => ['billing_routes' => [$route]]]);
        $adapter = new FlexCrmBillingRouteSupport($config);
        self::assertSame('v2', $adapter->qualify($basis, 'tokens/2', 'token', $price)?->version);
        self::assertNull($adapter->qualify($basis, 'tokens/1', 'token', $price));
        self::assertNull($adapter->qualify($basis, 'tokens/2', 'request', $price));
        $config->set('tariffler.billing_routes', [$route, $route]);
        self::assertNull($adapter->qualify($basis, 'tokens/2', 'token', $price));
        $route['valid_until'] = '2000-01-01T00:00:00Z';
        $config->set('tariffler.billing_routes', [$route]);
        self::assertNull($adapter->qualify($basis, 'tokens/2', 'token', $price));
    }

    public function test_catalog_publication_is_idempotent_and_orthogonal_slots_compose(): void
    {
        $fixture = new EntitlementsDatabaseFixture();
        try {
            [$app, $db] = $fixture->boot();
            $space = $app['config']->get('tariffler.space_id');
            $seeder = $app->make(TariffCatalogSeeder::class);
            $versions = $seeder->seed();
            $epoch = $db->table('entitlements.trf_spaces')->where('id', $space)->value('policy_epoch');
            self::assertSame($versions, $seeder->seed());
            self::assertSame($epoch, $db->table('entitlements.trf_spaces')->where('id', $space)->value('policy_epoch'));
            self::assertCount(16, $versions);
            self::assertSame(16, $db->table('entitlements.trf_plan_versions')->count());
            self::assertSame(3, $db->table('entitlements.cp_vertical_catalog')->count());
            self::assertSame($versions['solo'], $db->table('entitlements.trf_plan_versions')->where('id', $versions['smb_pro'])->value('base_version_id'));
            self::assertSame($versions['smb_pro'], $db->table('entitlements.trf_plan_versions')->where('id', $versions['enterprise'])->value('base_version_id'));

            $account = new \Tariffler\Core\Data\Ref('flexcrm', 'account', (string) Str::uuid7());
            $actor = new \Tariffler\Core\Data\Ref('flexcrm', 'identity', (string) Str::uuid7());
            $authority = new \Tariffler\Core\Data\Ref('flexcrm', 'authority', 'global_identity');
            $from = new DateTimeImmutable('-1 minute');
            $plan = $this->assign($app, $space, $account, $versions['solo'], $app->make(TariffCatalog::class)->slotKey('plan'), 100, $from);
            $this->assign($app, $space, $account, $versions['app:construction'], 'app:construction', 200, $from);
            $this->assign($app, $space, $account, $versions['addon:storage'], 'addon:storage', 300, $from);
            $this->seedAuthorityHeads($app, $space, $account, $actor, $authority);

            $keys = ['vert.construction.enabled', 'org.holding_mode', 'storage.gb.max', 'storage.active_bytes'];
            $grant = $this->grant($db, $space, $account, $actor);
            $reader = $app->make(EntitlementReader::class);
            $decisions = $reader->decideMany($grant, $keys);
            self::assertTrue($decisions['vert.construction.enabled']->allowed);
            self::assertFalse($decisions['org.holding_mode']->allowed);
            self::assertSame('20', $decisions['storage.gb.max']->limit);
            self::assertSame('21474836480', $decisions['storage.active_bytes']->limit);

            $this->override($app, $db, $space, $account, $authority, 'vert.construction.enabled', $from,
                \Tariffler\Core\Enums\OverrideAction::LocalBlock, null, null);
            $this->override($app, $db, $space, $account, $authority, 'storage.gb.max', $from,
                \Tariffler\Core\Enums\OverrideAction::NarrowLimit, $plan, ['rule_state' => 'limited', 'limit_minor' => '8']);
            $decisions = $reader->decideMany($grant, $keys);
            self::assertFalse($decisions['vert.construction.enabled']->allowed);
            self::assertSame('local_block', $decisions['vert.construction.enabled']->reason);
            self::assertSame('8', $decisions['storage.gb.max']->limit);

            $subject = new \Tariffler\Core\Data\SubjectRef(new \Tariffler\Core\Data\Ref('tariffler', 'space', $space), $account, $actor);
            $native = $app->make(\Tariffler\Core\Access\DecideAccess::class);
            self::assertFalse($native->decideMany($subject, ['storage.gb.max'])->allows('storage.gb.max'));
            $heads = $app->make('db')->connection('p31_maintenance')->table('entitlements.trf_authority_heads')
                ->where('space_id', $space)->where('head_kind', 'subject');
            $heads->update(['stream_gap' => true]);
            self::assertSame('authority_unavailable', $reader->decideMany($grant, ['storage.gb.max'])['storage.gb.max']->reason);
            $heads->update(['stream_gap' => false, 'blocked' => true]);
            self::assertSame('authority_revoked', $reader->decideMany($grant, ['storage.gb.max'])['storage.gb.max']->reason);
            self::assertNull($app->make(AuthorityContext::class)->current());
            $this->assertOverlappingAssignmentRejected($db, $space, $plan);
        } finally {
            try {
                $fixture->close();
            } finally {
                HandleExceptions::flushState($this);
            }
        }
    }

    private function assign(
        Application $app, string $space, \Tariffler\Core\Data\Ref $account, string $version,
        string $slot, int $priority, DateTimeImmutable $from,
    ): string {
        $command = $app->make(\Tariffler\Core\Catalog\AssignPlan::class);
        $evidence = new \Tariffler\Core\Data\Ref('flexcrm', 'evidence', 'catalog-test');
        $input = $command::input($version, $account, $from, null, $evidence, slot: $slot, priority: $priority);
        $operation = 'assign:'.$slot;
        $proof = $this->proof($space, $command::ACTION, $slot, $operation, $input);
        $result = $command->assign($space, $slot, $version, $account, $from, null, 0, $operation, $proof, $evidence, slot: $slot, priority: $priority);
        self::assertNotNull($result->resultRef, $result->rejection ?? '');

        return $result->resultRef;
    }

    private function override(
        Application $app, PostgresConnection $db, string $space, \Tariffler\Core\Data\Ref $account,
        \Tariffler\Core\Data\Ref $authority, string $key, DateTimeImmutable $from,
        \Tariffler\Core\Enums\OverrideAction $action, ?string $assignment, ?array $value,
    ): void {
        $command = $app->make(\Tariffler\Core\Catalog\SetOverride::class);
        $evidence = new \Tariffler\Core\Data\Ref('flexcrm', 'evidence', 'override-test');
        $feature = $db->table('entitlements.trf_features')->where('space_id', $space)->where('feature_key', $key)->value('id');
        $operation = 'override:'.$key;
        $input = $command::input($account, $feature, $action, $from, null, $authority, $evidence,
            assignmentId: $assignment, value: $value, priority: 1000);
        $result = $command->override($space, $key, $account, $feature, $action, $from, null, 0,
            $operation, $this->proof($space, $command::ACTION, $key, $operation, $input), $authority, $evidence,
            assignmentId: $assignment, value: $value, priority: 1000);
        self::assertNotNull($result->resultRef, $result->rejection ?? '');
    }

    /** @param array<string, mixed> $input */
    private function proof(string $space, string $action, string $resource, string $operation, array $input): \Tariffler\Core\Data\AdminProof
    {
        $source = new \Tariffler\Core\Data\Ref('flexcrm', 'service', 'entitlements-test');
        $digest = \Tariffler\Core\Data\AdminProof::digest($source, $source, $space, $action, $resource, $operation, 0, $input);

        return new \Tariffler\Core\Data\AdminProof($source, $source, $space, $action, $resource, $operation, $digest, new DateTimeImmutable('+60 seconds'));
    }

    private function seedAuthorityHeads(
        Application $app, string $space, \Tariffler\Core\Data\Ref $account, \Tariffler\Core\Data\Ref $actor,
        \Tariffler\Core\Data\Ref $authority,
    ): void {
        $db = $app->make('db')->connection('p31_maintenance');
        $data = [
            'space_id' => $space, 'authority_ref' => $authority->key(), 'stream_scope_ref' => $account->key(),
            'epoch' => 4, 'observed_through' => 9, 'stream_gap' => false, 'blocked' => false, 'proof_policy_version' => '1',
        ];
        $db->table('entitlements.trf_authority_heads')->insert([
            $data + ['head_kind' => 'stream', 'scope_key' => '*'],
            $data + ['head_kind' => 'subject', 'scope_key' => $actor->key()],
        ]);
    }

    private function grant(PostgresConnection $db, string $space, \Tariffler\Core\Data\Ref $account, \Tariffler\Core\Data\Ref $actor): AuthorityGrant
    {
        $time = \Tariffler\Core\Storage\CommandJournal::now($db);

        return new AuthorityGrant($space, $account->externalId, $actor->type, $actor->externalId, 'decide', null, null,
            4, 9, $time, $time->modify('+45 seconds'), hash('sha256', 'verified test authorization'));
    }

    private function assertOverlappingAssignmentRejected(PostgresConnection $db, string $space, string $assignment): void
    {
        $duplicate = (string) Str::uuid7();
        $db->table('entitlements.trf_assignments')->insert(['space_id' => $space, 'id' => $duplicate, 'assignment_key' => 'duplicate']);
        try {
            $db->insert(<<<'SQL'
                INSERT INTO entitlements.trf_assignment_revisions
                    (space_id, id, assignment_id, revision, segment, subject_ref, slot, plan_version_id,
                     priority, funding_mode, valid, known, recorded_at, evidence_ref)
                SELECT space_id, pg_catalog.uuidv7(), ?, 1, 1, subject_ref, 'plan', plan_version_id,
                       priority, funding_mode, valid, known, recorded_at, evidence_ref
                  FROM entitlements.trf_assignment_revisions
                 WHERE space_id = ? AND assignment_id = ?
                SQL, [$duplicate, $space, $assignment]);
            self::fail('Overlapping assignment was accepted.');
        } catch (QueryException $failure) {
            self::assertSame('23P01', $failure->errorInfo[0]);
        }
    }
}
