<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Messenger;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Runtime\Operations\RecursiveBoundarySchemaValidator;
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexCrm\Messenger\MessengerFeaturesServiceProvider;
use FlexCrm\Modules\Messenger\Application\Pipeline\ValidateTariffEntitlementStage;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\MessengerModuleManifest;
use FlexCrm\Modules\Messenger\Presentation\Http\EntityDiscussions\EntityDiscussionRoutes;
use FlexCrm\Modules\Messenger\Presentation\Http\Middleware\{RequireMessengerTariff, RequireOmnichannelWebhookEntitlement};
use FlexCrm\Modules\Notifications\NotificationsModuleManifest;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;

$repoRoot = dirname(__DIR__, 4);
if (! class_exists(SdkManifestBridge::class)) {
    require_once $repoRoot.'/tools/src/Manifest/SdkManifestBridge.php';
}
if (! function_exists('Illuminate\Filesystem\join_paths') || ! function_exists('Illuminate\Support\value') || ! function_exists('laravel_cloud')) {
    $laravelRoot = dirname((string) (new ReflectionClass(Application::class))->getFileName(), 2);
    foreach (['/Collections/functions.php', '/Collections/helpers.php', '/Filesystem/functions.php', '/Foundation/helpers.php', '/Support/functions.php', '/Support/helpers.php'] as $helper) {
        if (is_file($laravelRoot.$helper)) {
            require_once $laravelRoot.$helper;
        }
    }
}

final class MessengerContractQualificationTest extends TestCase
{
    public function testFrozenMcpDescriptorsMatchContributorsAndCanonicalHashes(): void
    {
        $root = dirname(__DIR__, 4);
        $raw = (string) file_get_contents($root.'/contracts/messenger/mcp-tools.json');
        $catalog = json_decode($raw, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $catalog);
        self::assertSame(2, $catalog->schema_version);
        self::assertSame('messenger', $catalog->cell);
        self::assertSame(
            SdkManifestBridge::AOT_ED25519_PUBLIC_KEYRING[$catalog->ed25519_key_id] ?? null,
            $catalog->ed25519_public_key,
        );

        $jcs = new JcsCanonicalizer();
        $unsignedCatalog = clone $catalog;
        unset($unsignedCatalog->ed25519_signature);
        self::assertTrue(sodium_crypto_sign_verify_detached(
            base64_decode((string) $catalog->ed25519_signature, true),
            $jcs->canonicalize(json_encode($unsignedCatalog, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), zeroFloat: true),
            base64_decode((string) $catalog->ed25519_public_key, true),
        ));

        $tools = array_values(array_filter($catalog->tools, static fn (object $tool): bool => $tool->owner_cell === 'messenger'));
        self::assertCount(19, $tools);
        $names = array_column($tools, 'name');
        self::assertCount(19, array_unique($names));
        self::assertContains('notifications_inbox_list', $names);
        self::assertContains('messenger_discussion_post_internal_message', $names);

        $boundaryValidator = new RecursiveBoundarySchemaValidator();
        $policy = SdkManifestBridge::defaultBoundaryPolicy();
        $validator = new Validator();
        $schema = json_decode((string) file_get_contents($root.'/contracts/_shared/mcp-tool-descriptor.v2.schema.json'), flags: JSON_THROW_ON_ERROR);

        foreach ($tools as $descriptor) {
            self::assertSame(2, $descriptor->schema_version);
            self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $descriptor->operation_id);
            self::assertNotEmpty($descriptor->required_permissions);
            $unsigned = clone $descriptor;
            unset($unsigned->contract_hash);
            self::assertSame(
                'jcs-sha256-v1:'.hash('sha256', $jcs->canonicalize(json_encode($unsigned, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), zeroFloat: true)),
                $descriptor->contract_hash,
            );
            /** @var array<string, mixed> $inputSchema */
            $inputSchema = json_decode(json_encode($descriptor->input_schema, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            $boundaryValidator->validate($inputSchema, $policy, isInput: true);
            /** @var array<string, mixed> $outputSchema */
            $outputSchema = json_decode(json_encode($descriptor->output_schema, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            $boundaryValidator->validate($outputSchema, $policy, isInput: false);

            $result = $validator->validate($descriptor, $schema);
            self::assertTrue($result->isValid(), $result->error() === null
                ? $descriptor->name
                : $descriptor->name.': '.json_encode((new ErrorFormatter())->format($result->error()), JSON_THROW_ON_ERROR));
        }

        $bridge = new SdkManifestBridge();
        $compiledTools = [];
        foreach ([new MessengerModuleManifest(), new NotificationsModuleManifest()] as $manifest) {
            $spec = $bridge->bridgeModuleManifest($manifest);
            foreach ($spec->operations as $op) {
                if (is_array($op->mcp) && isset($op->mcp['name'])) {
                    $compiledTools[] = (string) $op->mcp['name'];
                }
            }
        }
        sort($compiledTools, SORT_STRING);
        $sortedNames = $names;
        sort($sortedNames, SORT_STRING);
        self::assertSame($compiledTools, $sortedNames);
    }

    public function testWireConsumersMatchTheServiceManifest(): void
    {
        $root = dirname(__DIR__, 4);
        $service = json_decode((string) file_get_contents($root.'/apps/messenger/service.json'), true, flags: JSON_THROW_ON_ERROR);
        $wire = json_decode((string) file_get_contents($root.'/contracts/messenger/wire.json'), true, flags: JSON_THROW_ON_ERROR);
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
                    self::assertSame('messenger.tariff_feature_disabled', $problem->errorCode);
                }
            }
            foreach ([
                ['/internal/v1/messenger/erasure/purge-subject', 'POST', 'MessengerErasureWireController@purgeSubject'],
                ['/internal/v1/messenger/erasure/'.$id, 'GET', 'MessengerErasureWireController@getStatus'],
                ['/internal/v1/notifications/dispatch-batch', 'POST', 'NotificationDispatchWireController@__invoke'],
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
