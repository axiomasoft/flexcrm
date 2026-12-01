<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Crm\Contract;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Crm\Application\Consent\Services\MarketingConsentService;
use FlexCrm\Modules\Crm\Application\Consent\Ports\MarketingConsentStore;
use FlexCrm\Modules\Crm\Application\Consent\SuppressionReason;
use FlexCrm\Modules\Crm\Application\Consent\Ports\UnsubscribeTokenResolver;
use FlexCrm\Modules\Crm\Contracts\CrmProblem;
use FlexCrm\Modules\Crm\Presentation\Http\Controllers\UnsubscribeController;
use FlexCrm\Modules\Crm\Presentation\Http\Controllers\UnsubscribeRequest;
use FlexCrm\Modules\Crm\Presentation\Http\Routes\CrmApiServiceProvider;
use FlexCrm\Modules\Crm\Presentation\Wire\CrmWireOperationCatalog;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Database\Connection;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

require_once dirname(__DIR__, 4).'/packages/runtime/src/bootstrap.php';
foreach ([
    'Contracts/CrmProblem',
    'Application/Consent/Ports/MarketingConsentStore',
    'Application/Consent/Services/MarketingConsentService',
    'Application/Consent/SuppressionReason',
    'Application/Consent/Ports/UnsubscribeTokenResolver',
    'Presentation/Http/Controllers/UnsubscribeController',
    'Presentation/Http/Controllers/UnsubscribeRequest',
    'Presentation/Http/Routes/CrmApiServiceProvider',
    'Presentation/Wire/CrmWireOperationCatalog',
] as $source) {
    require_once dirname(__DIR__, 4).'/modules/crm/Crm/src/'.$source.'.php';
}

final class CrmCoreOpenApiContractTest extends TestCase
{
    private const ROOT = __DIR__.'/../../../..';
    private const DIRECTORY = self::ROOT.'/contracts/api/v1/crm/';
    private const METHODS = ['get', 'post', 'patch', 'put', 'delete'];
    private const SURFACES = ['crm', 'tasks', 'processes', 'smart-processes', 'views'];

    private const PROFILE_SCHEMA = <<<'JSON'
        {
          "$schema": "https://json-schema.org/draft/2020-12/schema",
          "type": "object",
          "required": ["openapi", "info", "paths", "components", "security"],
          "properties": {
            "openapi": {"const": "3.1.0"},
            "info": {
              "type": "object",
              "required": ["title", "version"],
              "properties": {"title": {"type": "string", "minLength": 1}, "version": {"const": "1.0.0"}}
            },
            "paths": {
              "type": "object",
              "minProperties": 1,
              "propertyNames": {"pattern": "^/api/v1/(crm|tasks|processes|smart-processes|views)(/|$)"},
              "additionalProperties": {
                "type": "object",
                "minProperties": 1,
                "propertyNames": {"enum": ["get", "post", "put", "patch", "delete"]},
                "additionalProperties": {
                  "type": "object",
                  "required": ["operationId", "responses", "x-azguard", "x-rls"],
                  "properties": {
                    "operationId": {"type": "string", "minLength": 1},
                    "responses": {
                      "type": "object", "minProperties": 4,
                      "propertyNames": {"pattern": "^[245][0-9]{2}$"}
                    },
                    "x-azguard": {"oneOf": [
                      {"type": "object", "required": ["permissions", "transaction_level"],
                        "properties": {
                          "permissions": {"type": "array", "minItems": 1, "uniqueItems": true,
                            "items": {"type": "string", "pattern": "^(crm|tsk|proc|sp|core)\\."}},
                          "transaction_level": {"const": 0}
                        }},
                      {"const": {"admission": "opaque_unsubscribe_token"}}
                    ]},
                    "x-rls": {"type": "object", "required": ["required", "schema"],
                      "properties": {"required": {"const": true}, "schema": {"enum": ["crm", "tasks"]}}
                    }
                  }
                }
              }
            }
          }
        }
        JSON;

    public static function surfaces(): iterable
    {
        foreach (self::SURFACES as $surface) {
            yield $surface => [$surface];
        }
    }

    #[DataProvider('surfaces')]
    public function testOpenApiDocumentsConformToTheRestContractProfile(string $surface): void
    {
        $document = self::document($surface);
        $result = (new Validator())->validate(json_decode(json_encode($document, JSON_THROW_ON_ERROR)), self::PROFILE_SCHEMA);
        self::assertTrue($result->isValid(), $result->error() === null
            ? '' : json_encode((new ErrorFormatter())->format($result->error()), JSON_THROW_ON_ERROR));
        self::assertSame('object', $document['components']['schemas']['Problem']['type']);
        self::assertArrayHasKey('application/problem+json', $document['components']['responses']['Problem']['content']);
        self::assertReferencesResolve($document, $document);

        $ids = [];
        foreach (self::operations($document) as [$method, $path, $operation]) {
            $id = $operation['operationId'];
            self::assertArrayNotHasKey($id, $ids);
            $ids[$id] = true;
            if ($method === 'get' || str_ends_with($path, '/duplicates') || str_ends_with($path, '/unsubscribe/{token}')) {
                continue;
            }

            self::assertContains(['$ref' => '#/components/parameters/IdempotencyKey'], $operation['parameters'], $id);
        }
    }

    public function testWireInventoryAndEventFamiliesAreNonemptyAndCanonical(): void
    {
        $wire = json_decode(file_get_contents(self::ROOT.'/contracts/crm/wire-operations.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('crm', $wire['cell']);
        self::assertSame(0, $wire['entry_transaction_level']);
        self::assertCount(20, $wire['operations']);
        self::assertSame(500, $wire['operations']['crm.entities.exists_batch']['request']['properties']['refs']['maxItems']);
        $app = $this->createStub(ApplicationContract::class);
        $app->method('basePath')->willReturnCallback(static fn (string $path): string => self::ROOT.'/apps/crm/'.$path);
        $catalog = CrmWireOperationCatalog::load($app);
        self::assertNull($catalog->operation('/internal/v1/crm/unregistered'));
        foreach ($wire['operations'] as $name => $operation) {
            $route = $catalog->operation($operation['path']);
            self::assertNotNull($route);
            self::assertSame($name, $route->name);
            self::assertSame($operation['mutation'], $route->mutation);
            self::assertMatchesRegularExpression('/\Acrm\.(crm|tasks|processes|entities)\.[a-z_]+\z/', $name);
            self::assertSame('POST', $operation['method']);
            self::assertNotEmpty($operation['callers']);
            if ($operation['mutation']) {
                self::assertSame('jcs-sha256-v1', $operation['idempotency']);
                self::assertSame('command_in_progress', $operation['conflict_code']);
            }
        }

        $async = Yaml::parseFile(self::ROOT.'/contracts/crm/events.asyncapi.yaml');
        self::assertSame('3.0.0', $async['asyncapi']);
        self::assertNotEmpty($async['channels']);
        self::assertSame(array_keys($async['channels']), array_keys($async['components']['messages']));
        self::assertReferencesResolve($async, $async);
        foreach ($async['channels'] as $name => $channel) {
            self::assertMatchesRegularExpression('/\A(?:crm|tsk|proc|sp|core)\./', $name);
            self::assertSame(str_replace('.by_slug.', '.{slug}.', $name), $channel['address']);
            $message = $async['components']['messages'][$name];
            self::assertSame($channel['address'], $message['name']);
            self::assertSame(1, $message['x-schema-version']);
            self::assertNotEmpty($message['x-ordering-key']);
            self::assertNotEmpty($message['x-consumer-cells']);
            self::assertNotEmpty($message['payload']['required']);
        }
    }

    #[Group('p49-live')]
    public function testPublishedRestOperationsMatchRegisteredTenantRoutes(): void
    {
        $app = require self::ROOT.'/apps/crm/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $routes = $app->make(Router::class)->getRoutes();
        $unmatched = [];
        foreach (self::SURFACES as $surface) {
            foreach (self::operations(self::document($surface)) as [$method, $path, $operation]) {
                $uri = strtr($path, ['{slug}' => 'ticket', '{key}' => 'reference', '{token}' => str_repeat('a', 43)]);
                $uri = preg_replace('/\{[^}]+\}/', '0194f3a0-0005-7000-8000-000000000006', $uri);
                try {
                    $route = $routes->match(Request::create($uri, strtoupper($method)));
                    if (!array_intersect(['api', 'throttle:api-read', 'throttle:api-write'], $route->middleware())) {
                        $unmatched[] = $operation['operationId'].' has no tenant API middleware';
                    }
                } catch (HttpExceptionInterface $error) {
                    $unmatched[] = strtoupper($method).' '.$path.' returned '.$error->getStatusCode();
                }
            }
        }

        self::assertSame([], $unmatched);
    }

    #[Group('p49-baseline')]
    public function testRestContractsRemainCompatibleWithTheApprovedArchive(): void
    {
        $output = sys_get_temp_dir().'/p49-contracts-'.bin2hex(random_bytes(16));
        try {
            $extract = new Process([PHP_BINARY, 'tools/bin/extract-contracts-baseline', '--out='.$output], self::ROOT);
            $extract->mustRun();
            $published = is_dir($output.'/contracts') ? $output.'/contracts' : $output;
            $previous = glob($published.'/api/v1/crm/*.openapi.yaml');
            self::assertNotEmpty($previous, 'The approved baseline must contain published CRM OpenAPI contracts.');
            $version = getenv('FLEXCRM_OASDIFF_VERSION');
            self::assertIsString($version);
            self::assertMatchesRegularExpression('/\A\d+\.\d+\.\d+\z/', $version);
            $tool = new Process(['oasdiff', '--version'], self::ROOT);
            $tool->mustRun();
            self::assertMatchesRegularExpression('/(?<![\d.])v?'.preg_quote($version, '/').'(?![\d.])/', $tool->getOutput());
            foreach ($previous as $old) {
                $candidate = self::DIRECTORY.basename($old);
                self::assertFileExists($candidate);
                (new Process(['oasdiff', 'breaking', '--fail-on', 'ERR', $old, $candidate], self::ROOT))->mustRun();
            }
        } finally {
            if (is_dir($output)) {
                (new Filesystem())->deleteDirectory($output);
            }
        }
    }

    public function testMarketingDispatchRequiresActiveConsentBeforeStagingDelivery(): void
    {
        $store = $this->createMock(MarketingConsentStore::class);
        $store->expects(self::once())->method('lockRecipient');
        $store->expects(self::once())->method('hasActiveConsent')->willReturn(false);
        $store->expects(self::never())->method('stageDelivery');
        $this->expectExceptionObject(new CrmProblem('marketing_consent_required', 403, 'An active marketing consent is required.'));
        (new MarketingConsentService($this->consentDatabase(), $store))->stageDelivery('recipient', 'list', 'delivery');
    }

    public function testHardBounceAndComplaintRequireAManualSuppressionLift(): void
    {
        self::assertSame('manual_only', SuppressionReason::HardBounce->liftMode());
        self::assertSame('manual_only', SuppressionReason::Complaint->liftMode());
        $store = $this->createMock(MarketingConsentStore::class);
        $store->expects(self::once())->method('suppressionLiftMode')->willReturn(SuppressionReason::HardBounce->liftMode());
        $store->expects(self::never())->method('restoreConsent');
        $this->expectExceptionObject(new CrmProblem('suppression_manual_lift_required', 409, 'Manual review is required to lift this suppression.'));
        (new MarketingConsentService($this->consentDatabase(), $store))->resubscribe('recipient', 'list');
    }

    public function testSuppressAndRevokeUseOneTransactionAndPropagateTheFailure(): void
    {
        $store = $this->createMock(MarketingConsentStore::class);
        $database = $this->createMock(ScopedDatabasePort::class);
        $db = $this->createStub(Connection::class);
        $database->method('connection')->willReturn($db);
        $database->method('scope')->willReturn(self::consentScope());
        $inTransaction = false;
        $suppressed = false;
        $database->expects(self::once())->method('run')->willReturnCallback(
            static function (callable $work) use (&$inTransaction, &$suppressed): mixed {
                $inTransaction = true;
                try {
                    return $work();
                } catch (RuntimeException $error) {
                    $suppressed = false;
                    throw $error;
                } finally {
                    $inTransaction = false;
                }
            },
        );
        $store->expects(self::once())->method('suppress')->with($db, 'recipient', 'list', SuppressionReason::Complaint)
            ->willReturnCallback(static function () use (&$inTransaction, &$suppressed): void {
                self::assertTrue($inTransaction);
                $suppressed = true;
            });
        $store->expects(self::once())->method('revoke')->with($db, 'recipient', 'list')
            ->willReturnCallback(static function () use (&$inTransaction, &$suppressed): never {
                self::assertTrue($inTransaction && $suppressed);
                throw new RuntimeException('Revocation failure');
            });
        try {
            (new MarketingConsentService($database, $store))->suppressAndRevoke('recipient', 'list', SuppressionReason::Complaint);
            self::fail('The transaction must fail if revocation fails.');
        } catch (RuntimeException $error) {
            self::assertSame('Revocation failure', $error->getMessage());
        }
        self::assertFalse($suppressed);
    }

    public function testRfc8058RouteAllowsOnlyPost(): void
    {
        $token = str_repeat('r', 43);
        $path = '/api/v1/crm/unsubscribe/'.$token;
        $store = $this->createMock(MarketingConsentStore::class);
        $store->expects(self::once())->method('suppress')->with(self::anything(), 'recipient', 'list', SuppressionReason::Unsubscribe);
        $store->expects(self::once())->method('revoke')->with(self::anything(), 'recipient', 'list');
        $tokens = $this->createStub(UnsubscribeTokenResolver::class);
        $tokens->method('resolve')->willReturnMap([[$token, ['recipient_id' => 'recipient', 'list_id' => 'list']]]);

        $app = new Application(self::ROOT.'/apps/crm');
        $router = new Router(new Dispatcher($app), $app);
        $app->instance('router', $router);
        $app->instance(MarketingConsentStore::class, $store);
        $app->instance(UnsubscribeTokenResolver::class, $tokens);
        $previousApp = Facade::getFacadeApplication();
        Facade::clearResolvedInstance('router');
        Facade::setFacadeApplication($app);
        try {
            (new CrmApiServiceProvider($app))->boot();
            try {
                $router->getRoutes()->match(Request::create($path));
                self::fail('A GET route must not be registered for one-click unsubscribe.');
            } catch (HttpExceptionInterface $error) {
                self::assertSame(405, $error->getStatusCode());
            }
            $post = UnsubscribeRequest::create($path, 'POST', ['List-Unsubscribe' => 'One-Click'],
                server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']);
            $route = $router->getRoutes()->match($post);
            self::assertSame('crm.marketing.unsubscribe', $route->getName());
            self::assertSame(['List-Unsubscribe' => 'One-Click'], $post->validationData());
            $controller = new UnsubscribeController($tokens, new MarketingConsentService($this->consentDatabase(), $store));
            self::assertSame(200, $controller($post, $route->parameter('token'))->getStatusCode());
        } finally {
            Facade::clearResolvedInstance('router');
            Facade::setFacadeApplication($previousApp);
        }
    }

    private function consentDatabase(): ScopedDatabasePort
    {
        $database = $this->createStub(ScopedDatabasePort::class);
        $database->method('run')->willReturnCallback(static fn (callable $work): mixed => $work());
        $database->method('connection')->willReturn($this->createStub(Connection::class));
        $database->method('scope')->willReturn(self::consentScope());

        return $database;
    }

    private static function consentScope(): ScopeContext
    {
        return new ScopeContext('flexcrm', 'account', 'generation', 'company', ScopeMode::Scoped, ['company'],
            null, null, SchemaSearchPath::from(['crm', 'pg_temp']));
    }

    private static function document(string $surface): array
    {
        return Yaml::parseFile(self::DIRECTORY.$surface.'.openapi.yaml');
    }

    private static function operations(array $document): iterable
    {
        foreach ($document['paths'] as $path => $operations) {
            foreach (array_intersect_key($operations, array_flip(self::METHODS)) as $method => $operation) {
                yield [$method, $path, $operation];
            }
        }
    }

    private static function assertReferencesResolve(array $document, array $node): void
    {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                self::assertReferencesResolve($document, $value);
            } elseif ($key === '$ref') {
                self::assertStringStartsWith('#/', $value);
                $target = $document;
                foreach (explode('/', substr($value, 2)) as $segment) {
                    self::assertArrayHasKey($segment, $target, $value);
                    $target = $target[$segment];
                }
            }
        }
    }
}
