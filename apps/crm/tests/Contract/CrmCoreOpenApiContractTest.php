<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Crm\Contract;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Gate\Tests\FeatureContractsBaseline;
use FlexCrm\Modules\Sales\Presentation\Wire\CrmWireOperationCatalog;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

require_once dirname(__DIR__, 4).'/packages/runtime/src/bootstrap.php';
require_once dirname(__DIR__, 4).'/tools/tests/Gate/FeatureContractsBaseline.php';
foreach ([
    'Application/Consent/Ports/MarketingConsentStore',
    'Application/Consent/Services/MarketingConsentService',
    'Application/Consent/SuppressionReason',
    'Application/Consent/Ports/UnsubscribeTokenResolver',
    'Presentation/Http/Controllers/UnsubscribeController',
    'Presentation/Http/Controllers/UnsubscribeRequest',
    'Presentation/Http/Routes/CrmApiServiceProvider',
    'Presentation/Wire/CrmWireOperationCatalog',
] as $source) {
    require_once dirname(__DIR__, 4).'/modules/crm/Sales/src/'.$source.'.php';
}

final class CrmCoreOpenApiContractTest extends TestCase
{
    private const ROOT = __DIR__.'/../../../..';
    private const DIRECTORY = self::ROOT.'/contracts/api/v1/crm/';
    private const METHODS = ['get', 'post', 'patch', 'put', 'delete'];
    private const SURFACES = ['crm', 'tasks', 'processes', 'smart-processes', 'views'];

    private const CRM_PERMISSIONS = [
        'appendTimelineNote' => ['crm.{entity}.edit'],
        'claimConversation' => ['crm.conversation.edit'],
        'claimNextConversation' => ['crm.conversation.edit'],
        'convertConversation' => ['crm.conversation.edit', 'sales.request.create'],
        'createActivity' => ['crm.{entity}.edit'],
        'createRelation' => ['crm.{entity}.edit'],
        'deleteActivity' => ['crm.{entity}.edit'],
        'deleteRelation' => ['crm.{entity}.edit'],
        'getActivity' => ['crm.{entity}.view'],
        'getRelation' => ['crm.{entity}.edit'],
        'getTimeline' => ['crm.{entity}.view'],
        'hideTimelineEntry' => ['crm.{entity}.edit'],
        'listActivityRecords' => ['crm.{entity}.view'],
        'listConversations' => ['crm.conversation.edit'],
        'listRelationRecords' => ['crm.{entity}.edit'],
        'updateActivity' => ['crm.{entity}.edit'],
        'updateRelation' => ['crm.{entity}.edit'],
        'updateTimelineNote' => ['crm.{entity}.edit'],
    ];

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
                            "items": {"type": "string", "oneOf": [
                              {"pattern": "^(sales|tasks|projects|workflows|smart_process|core)\\."},
                              {"enum": ["crm.{entity}.view", "crm.{entity}.edit", "crm.conversation.edit"]}
                            ]}},
                          "transaction_level": {"const": 0}
                        }},
                      {"const": {"admission": "opaque_unsubscribe_token"}}
                    ]},
                    "x-rls": {"type": "object", "required": ["required", "schema"],
                      "properties": {"required": {"const": true}, "schema": {"enum": ["crm", "tasks", "projects"]}}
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
        $crmPermissions = [];
        foreach (self::operations($document) as [$method, $path, $operation]) {
            $id = $operation['operationId'];
            self::assertArrayNotHasKey($id, $ids);
            $ids[$id] = true;
            $guard = $operation['x-azguard'];
            foreach ($guard['permissions'] ?? [] as $permission) {
                if (str_starts_with($permission, 'crm.')) {
                    self::assertSame(0, $guard['transaction_level'], $id);
                    $crmPermissions[$id] = $guard['permissions'];
                }
            }
            if ($method === 'get' || str_ends_with($path, '/duplicates') || str_ends_with($path, '/unsubscribe/{token}')) {
                continue;
            }

            self::assertContains(['$ref' => '#/components/parameters/IdempotencyKey'], $operation['parameters'], $id);
        }
        ksort($crmPermissions, SORT_STRING);
        self::assertSame($surface === 'crm' ? self::CRM_PERMISSIONS : [], $crmPermissions);
    }

    public function testWireInventoryAndEventFamiliesAreNonemptyAndCanonical(): void
    {
        self::assertTrue(class_exists(DomainProblem::class));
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
            $message = $async['components']['messages'][$name];
            if ($name === 'org.files_directory.initialized.v1') {
                self::assertSame('files-directory:{assignment_id}', $message['x-ordering-key']);
                self::assertSame(['files'], $message['x-consumer-cells']);
            } elseif (in_array($name, ['task.result.submitted', 'task.result.accepted', 'task.result.returned', 'task.result.cancelled'], true)) {
                self::assertSame('tsk:task:{task_id}', $message['x-ordering-key']);
            } else {
                self::assertMatchesRegularExpression('/\A(?:crm|tsk|proc|sp|core)\./', $name);
            }
            self::assertSame(str_replace('.by_slug.', '.{slug}.', $name), $channel['address']);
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
        try {
            $app->make(Kernel::class)->bootstrap();
        } finally {
            restore_error_handler();
            restore_exception_handler();
        }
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
            FeatureContractsBaseline::extract($output);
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
