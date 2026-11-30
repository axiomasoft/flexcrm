<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Application\DualNarrowingPolicyCombiner;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyMode;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\AccessControl\Infrastructure\Fls\AntiOracleQueryAstGuard;
use FlexCrm\Modules\AccessControl\Infrastructure\Fls\FieldPolicyEnforcer;
use FlexCrm\Modules\AccessControl\Infrastructure\Fls\FieldPolicySearchReadProjector;
use FlexCrm\Modules\AccessControl\Infrastructure\Fls\LeakproofSearchColumnRouter;
use FlexCrm\Modules\AccessControl\Infrastructure\Seeders\SystemRoleCatalogSeeder;
use FlexCrm\Modules\OrgStructure\Contracts\Search\SearchReadProjectorPort;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgHttpBoundary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__.'/AzGuardRealSpiPipelineTest.php';

final class FourContourFlsAntiOracleTest extends AccessPipelinePostgresCase
{
    private const array SCHEMA = ['id', 'cost_price', 'margin', 'discount_pct', 'amount', 'contact', 'contact.phone', 'contact.email', 'contact.salary'];
    private const string TRACE = '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01';

    #[Group('unit')]
    public function testWriteProjectionAiRedactionAndExactFinancialCap(): void
    {
        $enforcer = new FieldPolicyEnforcer(new AntiOracleQueryAstGuard());
        $policy = $this->policy();
        $enforcer->assertWrite($policy, ['discount_pct' => '15.000', 'contact' => ['email' => 'a@example.test']]);
        foreach ([['amount' => '0'], ['cost_price' => '0'], ['discount_pct' => '15.0000000000000000001'],
            ['discount_pct' => 14.5], ['contact' => ['phone' => '123']], ['contact' => '{"phone":"123"}'],
            ['contact' => ['raw document']], ['unknown' => '0']] as $input) {
            try {
                $enforcer->assertWrite($policy, $input);
                self::fail('The protected field passed the write guard.');
            } catch (WireError $error) {
                self::assertSame(['field_write_forbidden', 403], [$error->errorCode, $error->status]);
            }
        }
        $record = ['id' => 'id', 'cost_price' => '1', 'margin' => '2', 'secret' => 'hidden',
            'contact' => [['phone' => '+7 999 002 1234', 'email' => 'a@example.test', 'salary' => '101']]];
        self::assertSame(['id' => 'id', 'contact' => [['phone' => '***1234', 'email' => 'a@example.test', 'salary' => '101']]],
            $enforcer->projectRead($policy, $record));
        self::assertSame(['id' => 'id', 'contact' => [['phone' => '***1234', 'email' => 'a@example.test']]], $enforcer->redactForAi($policy, $record));
        self::assertSame([], $enforcer->projectRead($policy, ['contact' => '{"phone":"123"}']));
        $agent = ResolvedFieldPolicy::resolve(self::SCHEMA, ['default_mode' => 'read_only', 'fields' => [
            'discount_pct' => ['mode' => 'read_write', 'max_write_value' => '10.05'],
            'contact.email' => ['mode' => 'masked', 'mask_strategy' => 'email_domain'],
        ]]);
        $combined = (new DualNarrowingPolicyCombiner())->intersect($policy, $agent);
        self::assertSame(FieldPolicyMode::Masked, $combined->mode('contact.email'));
        self::assertSame(FieldPolicyMode::Hidden, $combined->mode('margin'));
        self::assertSame('10.05', (string) $combined->rules['discount_pct']['cap']);
        self::assertSame(['contact' => [['phone' => '***1234', 'email' => '***@example.test', 'salary' => '101']]],
            $enforcer->projectRead($combined, ['contact' => $record['contact']]));
    }

    #[Group('unit')]
    public function testMaskedHiddenUnknownAndNestedQueriesReturnTheSameProblemBytes(): void
    {
        $guard = new AntiOracleQueryAstGuard();
        $guard->assertAllowed($this->policy(), ['filter' => ['$or' => [['contact' => ['email' => ['eq' => 'a@example.test']]], ['amount' => ['gt' => '1']]]],
            'sort' => '-amount', 'group_by' => 'id', 'distinct' => ['id'], 'agg' => ['min' => 'amount']]);
        $bodies = [];
        foreach (['filter[cost_price][gt]=100', 'filter[contact.phone][eq]=%2B7999', 'sort=-margin', 'filter[nonexistent_xyz][eq]=1',
            'group_by=contact.phone', 'agg[sum]=cost_price', 'distinct=margin', 'filter[contact][eq]=value'] as $query) {
            // Symfony retains dots inside nested paths while PHP normalizes top-level parameter names.
            $request = Request::create('/api/v1/search?'.$query);
            $request->headers->set('traceparent', self::TRACE);
            $response = (new OrgHttpBoundary())->handle($request, function (Request $request) use ($guard): JsonResponse {
                $guard->assertAllowed($this->policy(), $request->query->all());

                return new JsonResponse([]);
            });
            self::assertSame(400, $response->getStatusCode());
            self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
            $bodies[] = $response->getContent();
        }
        self::assertCount(1, array_unique($bodies));
        self::assertStringContainsString('"error_code":"invalid_query_field"', $bodies[0]);
    }

    #[Group('unit')]
    public function testLeakproofLookupAndSplitVectorSelection(): void
    {
        $router = new LeakproofSearchColumnRouter(new AntiOracleQueryAstGuard());
        self::assertSame(['sql' => 'email_lower = ?', 'bindings' => ['a@example.test']],
            $router->lookup('contact.email', false, 'A@Example.TEST', $this->policy()));
        self::assertSame(['sql' => 'email_lower ~>=~ ? AND email_lower ~<~ ?', 'bindings' => ['alice', 'alicf']],
            $router->lookup('contact.email', true, 'Alice', $this->policy()));
        $names = ResolvedFieldPolicy::resolve(['name', 'full_name'], ['default_mode' => 'read_only']);
        self::assertSame('search_vector_public', $router->fullTextColumn($names, 'company'));
        self::assertSame('search_vector_pii', $router->fullTextColumn($names, 'user'));
        try {
            $router->fullTextColumn($this->policy(), 'user');
            self::fail('A readable email qualified an unreadable directory name.');
        } catch (WireError $error) {
            self::assertSame('invalid_query_field', $error->errorCode);
        }
        $this->expectException(WireError::class);
        $router->lookup('contact.phone', true, '+7999', $this->policy());
    }

    #[Group('pg-integration')]
    public function testLiveSearchUsesTheRoleScopedProjector(): void
    {
        $this->startPostgres();
        $admin = $this->seedRole('company_admin', ['org.member.view' => []]);
        $accountant = $this->seedRole('accountant', ['org.member.view' => ['fields' => ['default_mode' => 'read_only',
            'explicit_deny' => ['full_name']]]]);
        self::assertInstanceOf(FieldPolicySearchReadProjector::class, $this->app->make(SearchReadProjectorPort::class));
        $success = $this->search($admin, 'Mercury');
        self::assertSame(200, $success->getStatusCode());
        self::assertStringContainsString('Mercury Member', $success->getContent());
        self::assertStringNotContainsString('payrollsecret', $success->getContent());
        self::assertStringNotContainsString('Foreign User', $success->getContent());
        $rejected = $this->search($accountant, 'Mercury');
        self::assertSame(400, $rejected->getStatusCode());
        self::assertStringContainsString('invalid_query_field', $rejected->getContent());
        self::assertSame($rejected->getContent(), $this->search($accountant, 'Unmatched')->getContent());
    }

    #[Group('pg-integration')]
    public function testSeededEmployeeAndSalesDirectoryPoliciesReturnTypedResults(): void
    {
        $this->startPostgres();
        $catalog = SystemRoleCatalogSeeder::catalog();
        foreach ([self::ACTOR, $this->member] as $user) {
            $this->admin->table('org.org_department_members')->insert([
                'company_id' => self::COMPANY, 'department_id' => $this->departments[0], 'user_id' => $user,
            ]);
        }
        foreach (['employee' => [self::ACTOR], 'sales_manager' => [self::ACTOR, $this->member]] as $slug => $expected) {
            $directory = $catalog[$slug]['org.member.view'];
            $role = $this->seedRole($slug, ['org.member.view' => [...$directory, 'scope' => $directory['scope']->value]]);
            $rows = self::json($this->search($role, 'Mercury'), 200)['data'];
            self::assertEqualsCanonicalizing($expected, array_column($rows, 'id'));
            self::assertSame(array_fill(0, count($expected), 'user'), array_column($rows, 'type'));
        }
    }

    #[Group('pg-integration')]
    public function testSearchRevocationIsIndependentOfWhetherTheQueryMatches(): void
    {
        $this->startPostgres();
        $role = $this->seedRole('company_admin', ['org.member.view' => []]);
        $real = $this->pipeline();
        $pipeline = $this->createMock(AccessPipelinePort::class);
        $pipeline->expects(self::exactly(2))->method('prepare')->willReturnCallback(function (...$args) use ($real): PreparedAuthorization {
            $auth = $real->prepare(...$args);
            $this->admin->table('access.acc_epoch_fence')->where('principal_id', self::ACTOR)
                ->where('company_id', self::COMPANY)->increment('access_epoch');

            return $auth;
        });
        $this->app->instance(AccessPipelinePort::class, $pipeline);
        foreach (['Mercury', 'Unmatched'] as $query) {
            self::assertSame('authorization_stale_revoked', self::json($this->search($role, $query), 403)['error_code']);
        }
    }

    private function search(array $role, string $query): Response
    {
        $request = Request::create('/api/v1/search?types=user&q='.rawurlencode($query));
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('traceparent', self::TRACE);
        $request->attributes->set(OrgAccessProof::class, $this->proof($role));

        return $this->dispatch($request, $this->selectRole($role));
    }

    private function policy(): ResolvedFieldPolicy
    {
        return ResolvedFieldPolicy::resolve(self::SCHEMA, ['default_mode' => 'read_write', 'explicit_deny' => ['cost_price', 'margin'], 'fields' => [
            'discount_pct' => ['mode' => 'read_write', 'max_write_value' => 15],
            'amount' => ['mode' => 'read_only'], 'contact.phone' => ['mode' => 'masked', 'mask_strategy' => 'phone_last4'],
        ]]);
    }
}
