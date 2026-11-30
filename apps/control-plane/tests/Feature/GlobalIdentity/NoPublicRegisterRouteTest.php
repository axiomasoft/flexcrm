<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\GlobalIdentity;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/IdentityInvariantsH1H4Test.php';

final class NoPublicRegisterRouteTest extends TestCase
{
    #[Group('identity-unit')]
    public function test_fortify_and_openapi_have_no_public_registration(): void
    {
        $cell = dirname(__DIR__, 3);
        $fortify = file_get_contents($cell.'/config/fortify.php');
        $openapi = file_get_contents(dirname($cell, 2).'/contracts/api/v1/paths/auth-identity.yaml');
        self::assertIsString($fortify);
        self::assertIsString($openapi);
        self::assertDoesNotMatchRegularExpression('/Features\s*::\s*registration\b/i', $fortify);
        self::assertDoesNotMatchRegularExpression('~/(?:register|sign-up|signup)(?:/|["\':\s]|$)~i', $openapi);
        self::assertStringContainsString('/sanctum/csrf-cookie', $openapi);
    }

    #[Group('identity-integration')]
    public function test_router_exposes_csrf_bootstrap_once_and_no_registration(): void
    {
        $cell = dirname(__DIR__, 3);
        require_once $cell.'/vendor/autoload.php';
        $app = IdentityFeatureHarness::bootWithRestoredHandlers(static function () use ($cell): Application {
            $app = require $cell.'/bootstrap/app.php';
            $app->make(Kernel::class)->bootstrap();

            return $app;
        });

        $csrf = 0;
        foreach ($app->make('router')->getRoutes() as $route) {
            $uri = $route->uri();
            self::assertDoesNotMatchRegularExpression('~(?:^|/)(?:register|sign-up|signup)(?:/|$)~i', $uri);
            if ($uri === 'sanctum/csrf-cookie') {
                ++$csrf;
                self::assertContains('GET', $route->methods());
            }
        }
        self::assertSame(1, $csrf);
    }
}
