<?php

declare(strict_types=1);

namespace FlexCrm\CrmCore\Tests\Feature\Entitlements;

use FlexChassis\Kernel\Problem\DomainProblem;
use App\Http\Middleware\EnsureFeatureLicensed;
use FlexChassis\Kernel\Entitlements\RequiresEntitlement;
use FlexCrm\ControlPlane\Tests\Feature\Entitlements\DownSnapshotWire;
use FlexCrm\ControlPlane\Tests\Feature\Entitlements\SnapshotRedisDouble;
use FlexCrm\ControlPlane\Tests\Feature\Entitlements\SnapshotTestKeys;
use FlexCrm\Modules\Organization\Infrastructure\Entitlements\TenantEntitlementCacheRepository;
use FlexCrm\Modules\Organization\Infrastructure\Entitlements\ThreeTierEntitlementResolver;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

$root = dirname(__DIR__, 5);
require_once $root.'/apps/central/tests/Feature/Entitlements/Ed25519SnapshotCryptoAndStalenessTest.php';
require_once $root.'/apps/crm/app/Http/Middleware/EnsureFeatureLicensed.php';
require_once $root.'/modules/crm/Organization/src/Presentation/Http/Requests/OrgAccessProof.php';
require_once $root.'/modules/crm/Organization/src/Domain/Problems/OrganizationProblems.php';

final class EnsureFeatureLicensedMiddlewareTest extends TestCase
{
    private SnapshotTestKeys $keys;
    private SnapshotRedisDouble $redis;
    private DownSnapshotWire $wire;

    protected function setUp(): void
    {
        $this->keys = new SnapshotTestKeys();
        $this->redis = new SnapshotRedisDouble();
        $this->wire = new DownSnapshotWire();
    }

    protected function tearDown(): void
    {
        $this->keys->close();
    }

    public function test_superadmin_company_owner_is_denied_unlicensed_features_with_zero_control_plane_calls(): void
    {
        $snapshot = $this->keys->snapshot(features: ['org.holding_mode' => false, 'vert.construction.enabled' => false]);
        $this->redis->values = [$snapshot->envelope($this->keys->jcs), null, '5'];
        $repo = $this->createStub(TenantEntitlementCacheRepository::class);
        $repo->method('find')->willReturn($this->keys->row($snapshot));
        $middleware = $this->middleware($repo, 10);
        foreach ([
            ['holding', 'org.holding_mode', 'base:plan'],
            ['construction', 'vert.construction.enabled', 'app:construction'],
        ] as [$method, $feature, $slot]) {
            $response = $middleware->handle($this->request($method), static fn () => self::fail('Unlicensed action executed.'));
            self::assertSame(403, $response->getStatusCode());
            self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
            $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('org.tariff_feature_disabled', $body['error_code']);
            self::assertSame($feature, $body['feature_key']);
            self::assertSame($slot, $body['required_slot']);
            self::assertNotEmpty($body['upgrade_hint']);
        }
        self::assertSame(0, $this->wire->calls);
    }

    public function test_fallback_adds_stale_header_and_rejects_unauthenticated_or_expired_requests(): void
    {
        $repo = $this->createStub(TenantEntitlementCacheRepository::class);
        $repo->method('find')->willReturn($this->keys->row($this->keys->snapshot()));
        $middleware = $this->middleware($repo, 899);
        $allowed = $middleware->handle($this->request('holding'), static fn () => new Response('ok'));
        self::assertSame(200, $allowed->getStatusCode());
        self::assertSame('stale', $allowed->headers->get('X-Entitlement-Cache-State'));

        $unauthenticated = $middleware->handle($this->request('holding', authenticated: false),
            static fn () => self::fail('Missing identity proof allowed an entitlement check.'));
        self::assertSame(403, $unauthenticated->getStatusCode());
        $expired = $this->middleware($repo, 901)->handle($this->request('holding'),
            static fn () => self::fail('Expired entitlement allowed an action.'));
        self::assertSame(503, $expired->getStatusCode());
        self::assertSame('org.entitlement_snapshot_stale', json_decode($expired->getContent(), true)['error_code']);
    }

    private function request(string $method, bool $authenticated = true): Request
    {
        $request = Request::create('/licensed', 'GET');
        $action = LicensedOrgActions::class.'@'.$method;
        $route = new Route(['GET'], '/licensed', ['uses' => $action, 'controller' => $action]);
        $request->setRouteResolver(static fn () => $route);
        if ($authenticated) {
            $id = SnapshotTestKeys::ACCOUNT;
            $request->attributes->set(OrgAccessProof::class,
                new OrgAccessProof($id, $id, $id, 'company_owner', 'spa', 'SuperAdmin', 1, 5, 1, ['*']));
        }

        return $request;
    }

    private function middleware(TenantEntitlementCacheRepository $repo, int $age): EnsureFeatureLicensed
    {
        return new EnsureFeatureLicensed(new ThreeTierEntitlementResolver(
            $this->redis, SnapshotTestKeys::wire($this->wire), SnapshotTestKeys::context(...), $repo, $this->keys->verifier(),
            static fn (): int => SnapshotTestKeys::ISSUED + $age,
        ));
    }
}

final class LicensedOrgActions
{
    #[RequiresEntitlement('org.holding_mode')]
    public function holding(): void {}

    #[RequiresEntitlement('vert.construction.enabled')]
    public function construction(): void {}
}
