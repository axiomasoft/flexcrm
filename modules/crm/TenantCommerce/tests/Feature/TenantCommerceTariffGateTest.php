<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Tests\Feature;

use App\Http\Middleware\EnsureFeatureLicensed;
use Closure;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Modules\TenantCommerce\Presentation\Http\Controllers\CommerceController;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

$root = dirname(__DIR__, 5);
require_once $root.'/modules/crm/Crm/tests/Unit/bootstrap.php';
require_once $root.'/apps/crm/app/Http/Middleware/EnsureFeatureLicensed.php';

final class TenantCommerceTariffGateTest extends TestCase
{
    public function test_disabled_slot_denies_even_a_superadmin(): void
    {
        $response = $this->middleware(['commerce.enabled'])->handle($this->request('products'),
            static fn () => self::fail('A disabled commerce slot reached the controller.'));
        self::assertSame(403, $response->getStatusCode());
        $problem = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('tariff_feature_disabled', $problem['error_code']);
        self::assertSame('app:tenant_commerce', $problem['required_slot']);
        self::assertSame('commerce.enabled', $problem['feature_key']);
    }

    public function test_inventory_and_subscriptions_can_be_denied_independently(): void
    {
        $middleware = $this->middleware(['commerce.inventory.enabled', 'commerce.subscriptions.enabled']);
        foreach (['inventory', 'subscriptions'] as $module) {
            $response = $middleware->handle($this->request($module), static fn () => self::fail('A disabled add-on was admitted.'));
            self::assertSame(403, $response->getStatusCode());
            $problem = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('commerce.'.$module.'.enabled', $problem['feature_key']);
            self::assertSame('app:tenant_commerce', $problem['required_slot']);
        }
        foreach (['products', 'quotes'] as $method) {
            self::assertSame(200, $middleware->handle($this->request($method), static fn () => new Response())->getStatusCode());
        }
    }

    private function request(string $method): Request
    {
        $action = CommerceController::class.'@'.$method;
        $request = Request::create('/api/v1/commerce/'.$method);
        $request->setRouteResolver(static fn () => new Route(['GET'], $request->getPathInfo(), ['uses' => $action, 'controller' => $action]));
        $id = '019a0000-0000-7000-8000-000000000001';
        $request->attributes->set(AccessProofContract::REQUEST_ATTRIBUTE,
            new OrgAccessProof($id, $id, $id, 'super_admin', 'spa', $id, 1, 2, 1, ['*']));

        return $request;
    }

    private function middleware(array $disabled): EnsureFeatureLicensed
    {
        $gate = $this->createStub(TariffGatePort::class);
        $gate->method('withinRequest')->willReturnCallback(static fn (Closure $work): mixed => $work($gate));
        $gate->method('requireFeature')->willReturnCallback(static function (string $account, string $feature) use ($disabled): EntitlementDecision {
            if (in_array($feature, $disabled, true)) {
                throw new WireError('tariff_feature_disabled', 403, 'The slot or feature is disabled.');
            }

            return new EntitlementDecision(2, false);
        });

        return new EnsureFeatureLicensed($gate);
    }
}
