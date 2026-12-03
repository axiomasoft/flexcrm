<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Messenger;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Messenger\MessengerFeaturesServiceProvider;
use FlexCrm\Modules\Messenger\Application\Pipeline\ValidateTariffEntitlementStage;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Mcp\MessengerMcpToolContributor;
use FlexCrm\Modules\Messenger\Presentation\Http\Middleware\{RequireMessengerTariff, RequireOmnichannelWebhookEntitlement};
use FlexCrm\Modules\Messenger\Presentation\Http\EntityDiscussions\EntityDiscussionRoutes;
use FlexCrm\Modules\Notifications\Infrastructure\Mcp\NotificationsMcpToolContributor;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

final class MessengerContractQualificationTest extends TestCase
{
    public function testFrozenMcpDescriptorsMatchContributorsAndCanonicalHashes(): void
    {
        $root = dirname(__DIR__, 4);
        $schema = json_decode(file_get_contents($root.'/contracts/_shared/mcp-tool-descriptor.schema.json'), flags: JSON_THROW_ON_ERROR);
        $catalog = json_decode(file_get_contents($root.'/contracts/messenger/mcp-tools.json'), flags: JSON_THROW_ON_ERROR);
        $catalog = array_values(array_filter($catalog, static fn (object $tool): bool => $tool->owner_cell === 'messenger'));
        self::assertCount(14, $catalog);
        $names = array_column($catalog, 'name');
        self::assertCount(14, array_unique($names));
        self::assertContains('notifications_list_notifications', $names);

        $validator = new Validator();
        $jcs = new JcsCanonicalizer();
        foreach ($catalog as $descriptor) {
            self::assertSame($descriptor->name, $descriptor->wire_name);
            $unsigned = clone $descriptor;
            unset($unsigned->contract_hash);
            self::assertSame($descriptor->contract_hash,
                'jcs-sha256-v1:'.hash('sha256', $jcs->canonicalize(json_encode($unsigned, JSON_THROW_ON_ERROR), true)));
            self::assertTrue($validator->validate($descriptor, $schema)->isValid(), $descriptor->name);
        }
        $contributors = [(new MessengerMcpToolContributor())(), (new NotificationsMcpToolContributor())()];
        self::assertSame($names, array_column(array_merge(...$contributors), 'name'));
    }

    public function testWireConsumersMatchTheServiceManifest(): void
    {
        $root = dirname(__DIR__, 4);
        $service = json_decode(file_get_contents($root.'/apps/messenger/service.json'), true, flags: JSON_THROW_ON_ERROR);
        $wire = json_decode(file_get_contents($root.'/contracts/messenger/wire.json'), true, flags: JSON_THROW_ON_ERROR);
        $inbound = array_filter($wire['operations'], static fn (array $op): bool => ($op['owner_cell'] ?? null) === 'messenger');
        self::assertEqualsCanonicalizing($service['provides']['http'], array_column($inbound, 'name'));
        $outbound = array_filter($wire['operations'], static fn (array $op): bool =>
            in_array('messenger', $op['consumer_cells'] ?? [], true));
        self::assertEqualsCanonicalizing($service['consumes']['http'], array_column($outbound, 'name'));
    }

    public function testRoutesSeparateSignedIngressAndOutboundManagement(): void
    {
        $previous = Application::getInstance();
        $app = new Application(dirname(__DIR__, 2));
        try {
            $app->instance('config', new Repository());
            $router = $app->make(Router::class);
            EntityDiscussionRoutes::register($router);
            $router->prefix('api')->group(dirname(__DIR__, 2).'/routes/api.php');
            $matched = $router->getRoutes()->match(Request::create('/webhooks/omni/telegram/live', 'POST'));
            self::assertContains(RequireOmnichannelWebhookEntitlement::class, $matched->middleware());
            $id = '0194f3a0-0004-7000-8000-000000000005';
            $gate = $this->createStub(TariffGatePort::class);
            $gate->method('hasFeature')->willReturn(false);
            $guard = new RequireMessengerTariff(new ValidateTariffEntitlementStage($gate));
            $access = new MessengerAccess(new ScopeContext('flexcrm', $id, 'v1', $id, ScopeMode::Scoped, [$id],
                $id, $id, SchemaSearchPath::from(['comms']), scopeGucNoun: 'company',
                binding: new TenantBindingExpectation('test', 'v1', '1')), false, []);
            foreach (['/api/v1/comms/omnichannel/'.$id.'/reply', '/api/v1/comms/omnichannel/'.$id.'/whisper',
                '/api/v1/discussions/deal/'.$id.'/messages'] as $path) {
                $request = Request::create($path, 'POST');
                $route = $router->getRoutes()->match($request);
                self::assertContains(RequireMessengerTariff::class, $route->middleware());
                $request->attributes->set(MessengerAccess::class, $access);
                try {
                    $guard->handle($request, static fn () => self::fail('Disabled Messenger write reached its action.'));
                } catch (DomainProblem $problem) {
                    self::assertSame(403, $problem->httpStatus());
                    self::assertSame('tariff_feature_disabled', $problem->legacyV1Code());
                }
            }
            foreach ([
                ['/api/v1/webhooks/subscriptions', 'POST', 'WebhookController@create'],
                ['/api/v1/webhooks/deliveries/'.$id.'/replay', 'POST', 'WebhookController@replay'],
            ] as [$path, $method, $action]) {
                $route = $router->getRoutes()->match(Request::create($path, $method));
                self::assertStringEndsWith($action, $route->getActionName());
            }
        } finally {
            Application::setInstance($previous);
        }
    }

    public function testMessengerProviderPreservesProcessScopeBindingValidation(): void
    {
        $previous = Application::getInstance();
        $envNames = ['AUDIT_ACCOUNT_ID', 'AUDIT_TENANT_INCARNATION', 'AUDIT_TENANT_RESOURCE_REF', 'AUDIT_TENANT_RECOVERY_GENERATION'];
        $savedEnv = [];
        foreach ($envNames as $name) {
            $savedEnv[$name] = getenv($name);
        }

        $app = new Application(dirname(__DIR__, 2));
        try {
            (new MessengerFeaturesServiceProvider($app))->register();
            putenv('AUDIT_ACCOUNT_ID=not-a-valid-uuid');
            putenv('AUDIT_TENANT_INCARNATION=inc-1');
            putenv('AUDIT_TENANT_RESOURCE_REF=res-1');
            putenv('AUDIT_TENANT_RECOVERY_GENERATION=gen-1');

            $this->expectException(\InvalidArgumentException::class);
            $app->make(CellProcessScope::class)->resolve();
        } finally {
            foreach ($savedEnv as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
            }
            Application::setInstance($previous);
        }
    }
}
