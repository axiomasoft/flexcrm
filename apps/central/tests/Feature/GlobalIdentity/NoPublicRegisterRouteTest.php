<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\GlobalIdentity;

use FlexCrm\Modules\Identity\Presentation\RegistrationController;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/IdentityInvariantsH1H4Test.php';

final class NoPublicRegisterRouteTest extends TestCase
{
    #[Group('identity-unit')]
    public function test_fortify_and_the_tenant_have_no_public_registration(): void
    {
        $cell = dirname(__DIR__, 3);
        $fortify = file_get_contents($cell.'/config/fortify.php');
        $openapi = file_get_contents(dirname($cell, 2).'/contracts/api/v1/paths/auth-identity.yaml');
        self::assertIsString($fortify);
        self::assertIsString($openapi);
        self::assertDoesNotMatchRegularExpression('/Features\s*::\s*registration\b/i', $fortify);
        foreach (new \DirectoryIterator(dirname($cell).'/crm/routes') as $routeFile) {
            if ($routeFile->getExtension() === 'php') {
                $tenantRoutes = file_get_contents($routeFile->getPathname());
                self::assertIsString($tenantRoutes);
                self::assertDoesNotMatchRegularExpression('~[/\'"](?:register|sign-up|signup|verify-email)(?:[/\'":\s]|$)~i', $tenantRoutes);
            }
        }
        self::assertStringContainsString('/sanctum/csrf-cookie', $openapi);
    }

    #[Group('identity-integration')]
    public function test_router_exposes_only_the_central_registration_and_one_csrf_bootstrap(): void
    {
        $cell = dirname(__DIR__, 3);
        require_once $cell.'/vendor/autoload.php';
        $app = IdentityFeatureHarness::bootWithRestoredHandlers(static function () use ($cell): Application {
            $app = require $cell.'/bootstrap/app.php';
            $app->make(Kernel::class)->bootstrap();

            return $app;
        });

        $csrf = 0;
        $registration = [];
        foreach ($app->make('router')->getRoutes() as $route) {
            $uri = $route->uri();
            if (preg_match('~(?:^|/)(?:register|sign-up|signup|verify-email)(?:/|$)~i', $uri) === 1) {
                self::assertSame(['POST'], $route->methods());
                $registration[$uri] = $route->getActionName();
            }
            if ($uri === 'sanctum/csrf-cookie') {
                ++$csrf;
                self::assertContains('GET', $route->methods());
            }
        }
        self::assertSame(1, $csrf);
        self::assertEquals([
            'api/v1/auth/register' => RegistrationController::class.'@register',
            'api/v1/auth/verify-email' => RegistrationController::class.'@verify',
        ], $registration);
    }
}
