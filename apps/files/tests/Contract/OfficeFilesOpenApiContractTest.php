<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Contract;

use FlexChassis\Wire\WireError;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexCrm\Gate\Tests\FeatureContractsBaseline;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Routes\FilesApiServiceProvider;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Routes\RequireIdleFilesRequest;
use FlexCrm\Modules\DocumentVault\Presentation\Wire\NodeBatchRequest;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

require_once dirname(__DIR__, 4).'/packages/runtime/src/bootstrap.php';
require_once dirname(__DIR__, 4).'/tools/tests/Gate/FeatureContractsBaseline.php';

final class OfficeFilesOpenApiContractTest extends TestCase
{
    private const ROOT = __DIR__.'/../../../..';

    private const METHODS = ['get', 'post', 'patch', 'put', 'delete', 'head', 'options'];

    private const FILES = ['drives', 'files', 'docs', 'sheets', 'templates', 'legal-holds'];

    private const PROFILE_SCHEMA = <<<'JSON'
        {
          "$schema": "https://json-schema.org/draft/2020-12/schema",
          "type": "object",
          "required": ["openapi", "info", "security", "paths", "components"],
          "properties": {
            "openapi": {"const": "3.1.0"},
            "info": {
              "type": "object",
              "required": ["title", "version"],
              "properties": {"title": {"type": "string", "minLength": 1}, "version": {"const": "1.0.0"}}
            },
            "security": {"type": "array", "minItems": 1},
            "paths": {
              "type": "object", "minProperties": 1,
              "propertyNames": {"pattern": "^/api/v1/(?:drives|files|docs|sheets|templates|legal-holds)(?:/|$)"},
              "additionalProperties": {
                "type": "object",
                "patternProperties": {"^(?:get|head|post|patch|put|delete|options)$": {"$ref": "#/$defs/operation"}},
                "properties": {"parameters": {"type": "array"}},
                "additionalProperties": false
              }
            }
          },
          "$defs": {
            "operation": {
              "type": "object",
              "required": ["operationId", "responses", "x-acl", "x-tariff"],
              "properties": {
                "operationId": {"type": "string", "pattern": "^[a-z][A-Za-z0-9]+$"},
                "responses": {
                  "type": "object", "minProperties": 4,
                  "propertyNames": {"pattern": "^[245][0-9]{2}$"}
                },
                "x-acl": {
                  "type": "object",
                  "required": ["permissions", "active_role_required", "scope", "schema"],
                  "properties": {
                    "permissions": {"type": "array", "minItems": 1, "uniqueItems": true,
                      "items": {"type": "string", "pattern": "^(files|node|drive)\\.[a-z_]+(?:\\.[a-z_]+)?$"}},
                    "active_role_required": {"const": true},
                    "scope": {"const": "company"},
                    "schema": {"const": "files"}
                  }
                },
                "x-tariff": {
                  "type": "object",
                  "required": ["slots", "exempts_super_admin"],
                  "properties": {
                    "slots": {"type": "array", "uniqueItems": true, "contains": {"const": "plan:base"}},
                    "exempts_super_admin": {"const": false},
                    "feature_key": {"enum": ["files.collab.enabled", "files.sheets.enabled", "files.templates.enabled"]},
                    "quota_key": {"const": "storage.active_bytes"}
                  }
                }
              }
            }
          }
        }
        JSON;

    /** @return iterable<string, array{string}> */
    public static function prefixes(): iterable
    {
        foreach (self::FILES as $prefix) {
            yield $prefix => [$prefix];
        }
    }

    #[DataProvider('prefixes')]
    public function testOpenApi31SchemaAndEveryOperationDeclareAclAndTariff(string $prefix): void
    {
        $api = self::document($prefix);
        $validator = new Validator();
        $result = $validator->validate(json_decode(json_encode($api, JSON_THROW_ON_ERROR)), self::PROFILE_SCHEMA);
        self::assertTrue($result->isValid(), $result->error() === null
            ? '' : json_encode((new ErrorFormatter())->format($result->error()), JSON_THROW_ON_ERROR));

        $operations = self::operations($api);
        self::assertNotEmpty($operations);
        self::assertCount(count($operations), array_unique(array_column($operations, 'operationId')));
        foreach ($api['paths'] as $path => $methods) {
            self::assertMatchesRegularExpression('~^/api/v1/'.preg_quote($prefix, '~').'(?:/|$)~', $path);
            preg_match_all('/\{([A-Za-z][A-Za-z0-9_]*)\}/', $path, $parameters);
            self::assertSame($parameters[1], array_column($methods['parameters'] ?? [], 'name'), $path);
        }
        foreach ($operations as $route => $operation) {
            self::assertArrayHasKey(401, $operation['responses'], $route);
            self::assertArrayHasKey(403, $operation['responses'], $route);
            foreach ($operation['responses'] as $status => $response) {
                if ($status >= 400) {
                    self::assertSame('#/components/responses/Problem', $response['$ref'] ?? null, $route);
                }
            }
            $tariff = $operation['x-tariff'];
            if (in_array($prefix, ['sheets', 'templates'], true)) {
                self::assertSame($prefix === 'sheets' ? 'files.sheets.enabled' : 'files.templates.enabled', $tariff['feature_key']);
            }
            if (str_contains($route, '/uploads/')) {
                self::assertContains('addon:storage', $tariff['slots']);
                self::assertSame('storage.active_bytes', $tariff['quota_key']);
            }
            if (str_contains($route, '/legal-holds')) {
                self::assertContains('addon:compliance_archive', $tariff['slots']);
            }
        }

        $problem = $api['components']['responses']['Problem'];
        self::assertSame('#/components/schemas/ProblemDetails', $problem['content']['application/problem+json']['schema']['$ref']);
        self::assertLocalReferencesResolve($api, $api);
    }

    public function testWireCatalogPreservesAdmissionAndBatchCeilings(): void
    {
        $wire = json_decode(file_get_contents(self::ROOT.'/contracts/files/wire-operations.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('files', $wire['cell']);
        self::assertSame(0, $wire['entry_transaction_level']);
        $operations = $wire['operations'];
        $postOperations = array_keys(array_filter($operations, static fn (array $op): bool => $op['method'] === 'POST'));
        sort($postOperations, SORT_STRING);
        self::assertSame([
            'files.acl.bump_permission_version',
            'files.acl.evaluate_batch',
            'files.blobs.bind_pointer',
            'files.documents.apply_proposal',
            'files.documents.get_read_snapshot',
            'files.drives.ensure_entity_drive',
            'files.entities.exists_batch',
            'files.entities.get_summary_batch',
            'files.entities.resolve_access_batch',
            'files.folders.create',
            'files.folders.list',
            'files.legal_hold.evaluate_batch',
            'files.legal_hold.place',
            'files.legal_hold.release',
            'files.nodes.copy_to_entity_drive',
            'files.nodes.create_collab_document',
            'files.nodes.create_univer_sheet',
            'files.nodes.detach_pointers',
            'files.nodes.get_meta',
            'files.nodes.get_meta_batch',
            'files.nodes.move',
            'files.nodes.promote_from_personal_drive',
            'files.nodes.request_erasure',
            'files.nodes.resolve_pointer_wire',
            'files.nodes.search',
            'files.nodes.update_grant',
            'files.projects.fence',
            'files.revisions.commit_rendered',
            'files.revisions.retain',
            'files.templates.render_from_snapshot',
            'files.templates.render_to_folder',
            'files.uploads.create_session',
            'templates.templates.describe_variables',
            'templates.templates.list',
            'templates.templates.render_from_entity',
        ], $postOperations);
        $projectFence = $operations['files.projects.fence'];
        self::assertSame('/internal/v1/files/projects/fence', $projectFence['path']);
        self::assertSame(['crm'], $projectFence['callers']);
        self::assertSame('wire-schemas/apply-project-fence.json', $projectFence['request']['$ref']);
        self::assertSame('wire-schemas/apply-project-fence.json#/$defs/receipt', $projectFence['responses'][200]['$ref']);
        $fenceSchema = json_decode(file_get_contents(self::ROOT.'/contracts/files/wire-schemas/apply-project-fence.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['projectId', 'resourceId', 'nextEpoch', 'decision', 'operationId'], $fenceSchema['required']);
        self::assertSame(['projectId', 'resourceId', 'appliedEpoch', 'operationId'], $fenceSchema['$defs']['receipt']['required']);
        self::assertSame('GET', $operations['files.nodes.get_erasure_status']['method']);
        self::assertSame(200, $operations['files.acl.evaluate_batch']['request']['properties']['node_ids']['maxItems']);
        self::assertSame(500, $operations['files.entities.exists_batch']['request']['properties']['node_ids']['maxItems']);
        self::assertSame([200, 202, 423], array_keys($operations['files.nodes.request_erasure']['responses']));
    }

    public function testFilesRouteDeclarationsRequireVerifiedScopeAndHavePublishedContracts(): void
    {
        require self::ROOT.'/apps/files/bootstrap/providers.php';
        $app = new Application(self::ROOT.'/apps/files');
        $app->instance('files', new Filesystem());
        $router = new Router(new Dispatcher(), new Container());
        new FilesApiServiceProvider($app)->boot($router);
        $routes = $router->getRoutes()->getRoutes();
        self::assertNotEmpty($routes);

        $published = [];
        foreach (self::FILES as $prefix) {
            $published += self::operations(self::document($prefix));
        }
        $published = array_combine(
            array_map(static fn (string $path): string => preg_replace('/\{[^}]+\}/', '{}', $path), array_keys($published)),
            $published,
        );
        $wire = json_decode(file_get_contents(self::ROOT.'/contracts/files/wire-operations.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($routes as $route) {
            if (str_starts_with($route->uri(), 'internal/')) {
                $declared = $wire['operations'][$route->getName()] ?? null;
                self::assertIsArray($declared);
                self::assertSame($declared['path'], '/'.$route->uri());
                self::assertSame([$declared['method']], $route->methods());

                continue;
            }
            self::assertContains('auth', $route->middleware());
            self::assertContains(RequireIdleFilesRequest::class, $route->middleware());
            $uri = preg_replace('/\{[^}]+\}/', '{}', '/'.$route->uri());
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                self::assertArrayHasKey($method.' '.$uri, $published);
            }
        }
    }

    public function testLockedProblemMatchesTheSharedRfc9457Schema(): void
    {
        require self::ROOT.'/apps/files/bootstrap/providers.php';
        $request = Request::create('/api/v1/files/nodes/example', 'DELETE', server: [
            'HTTP_TRACEPARENT' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
        ]);
        $problem = (new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:')))
            ->toRestResponse(DocumentVaultProblems::legalHoldLocked(), '4bf92f3577b34da6a3ce929d0e0e4736', $request->getPathInfo());
        self::assertSame('application/problem+json', $problem->headers->get('Content-Type'));
        self::assertSame(423, $problem->getStatusCode());
        $report = json_decode($problem->getContent(), flags: JSON_THROW_ON_ERROR);
        $schema = file_get_contents(self::ROOT.'/contracts/_shared/problem-details.v2.schema.json');
        self::assertTrue((new Validator())->validate($report, $schema)->isValid());
        self::assertSame('urn:flexcrm:error:files:blocked_by_legal_hold', $report->type);
        self::assertSame($request->getPathInfo(), $report->instance);
        self::assertSame('files.blocked_by_legal_hold', $report->error_code);
        self::assertSame('legal_hold_active', $report->legacy_error_code);
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $report->trace_id);
        self::assertFalse($report->retryable);
    }

    public function testWireBatchRejectsOversizeAndBoundaryParameters(): void
    {
        require self::ROOT.'/apps/files/bootstrap/providers.php';
        $ids = array_map(static fn (int $number): string => sprintf('00000000-0000-7000-8000-%012x', $number), range(1, 501));
        self::assertCount(200, NodeBatchRequest::fromPayload((object) ['node_ids' => array_slice($ids, 0, 200), 'ability' => 'edit'], true)->nodes);
        self::assertCount(500, NodeBatchRequest::fromPayload((object) ['node_ids' => array_slice($ids, 0, 500)], false)->nodes);
        foreach ([
            [true, ['node_ids' => array_slice($ids, 0, 201), 'ability' => 'view']],
            [false, ['node_ids' => $ids]],
            [false, ['node_ids' => [], 'company_id' => $ids[0]]],
            [true, ['node_ids' => [$ids[0], $ids[0]], 'ability' => 'download']],
            [true, ['node_ids' => [$ids[0]], 'ability' => 'manage']],
        ] as [$acl, $payload]) {
            try {
                NodeBatchRequest::fromPayload((object) $payload, $acl);
                self::fail('Invalid Wire node batch was accepted.');
            } catch (WireError $error) {
                self::assertSame(422, $error->status);
                self::assertSame('invalid_node_batch', $error->errorCode);
            }
        }
    }

    public function testEveryFilesEventHasItsOwnVersionedMessageAndOrderingKey(): void
    {
        $async = Yaml::parseFile(self::ROOT.'/contracts/files/events.asyncapi.yaml');
        self::assertSame('3.0.0', $async['asyncapi']);
        $messages = $async['components']['messages'];
        self::assertSame([
            'vaulter.node.created', 'vaulter.node.moved', 'vaulter.node.trashed', 'vaulter.node.purged',
            'vaulter.revision.committed', 'vaulter.acl.effective_permissions_changed', 'vaulter.inheritance.changed',
            'vaulter.sheets.projection_ready', 'vaulter.erasure.completed',
            'files.legal_hold.placed', 'files.legal_hold.released', 'files.render.completed', 'files.render.failed',
            'org.files_directory.initialized.v1',
        ], array_keys($messages));
        self::assertSame(array_keys($messages), array_keys($async['channels']));
        foreach ($messages as $name => $message) {
            self::assertSame($name, $async['channels'][$name]['address']);
            self::assertSame(1, $message['x-schema-version']);
            if ($name === 'org.files_directory.initialized.v1') {
                self::assertSame('files-directory:{assignment_id}', $message['x-ordering-key']);
                self::assertSame(['files'], $message['x-consumer-cells']);
            } else {
                self::assertSame(explode('.', $name)[0].':node:{node_id}', $message['x-ordering-key']);
            }
            self::assertNotEmpty($message['payload']['required']);
            self::assertNotEmpty($message['x-consumer-cells']);
        }
        self::assertLocalReferencesResolve($async, $async);
    }

    #[Group('p57-live')]
    public function testEveryPublishedRestOperationIsRegisteredInTheFilesApp(): void
    {
        $listed = new Process([PHP_BINARY, 'apps/files/artisan', 'route:list', '--path=api/v1', '--json'], self::ROOT);
        $listed->mustRun();
        $actual = [];
        foreach (json_decode($listed->getOutput(), true, flags: JSON_THROW_ON_ERROR) as $route) {
            $uri = preg_replace('/\{[^}]+\}/', '{}', '/'.$route['uri']);
            foreach (explode('|', $route['method']) as $method) {
                $actual[$method.' '.$uri] = true;
            }
        }
        foreach (self::FILES as $prefix) {
            foreach (self::operations(self::document($prefix)) as $route => $operation) {
                $signature = preg_replace('/\{[^}]+\}/', '{}', $route);
                self::assertArrayHasKey($signature, $actual, $operation['operationId']);
            }
        }
    }

    #[Group('p57-baseline')]
    public function testRestContractsRemainCompatibleWithTheApprovedNMinusOneArchive(): void
    {
        $base = sys_get_temp_dir().'/p57-contracts-'.bin2hex(random_bytes(16));
        try {
            FeatureContractsBaseline::extract($base);
            $published = is_dir($base.'/contracts') ? $base.'/contracts' : $base;
            $previous = glob($published.'/api/v1/files/*.openapi.yaml');
            self::assertNotEmpty($previous, 'The approved N−1 archive must contain published Files OpenAPI contracts.');
            $version = getenv('FLEXCRM_OASDIFF_VERSION');
            self::assertIsString($version, 'Use the supervisor-pinned oasdiff version.');
            self::assertMatchesRegularExpression('/\A\d+\.\d+\.\d+\z/D', $version);
            $tool = new Process(['oasdiff', '--version'], self::ROOT);
            $tool->mustRun();
            self::assertMatchesRegularExpression('/(?<![\d.])v?'.preg_quote($version, '/').'(?![\d.])/', $tool->getOutput());
            foreach ($previous as $old) {
                $candidate = self::ROOT.'/contracts/api/v1/files/'.basename($old);
                self::assertFileExists($candidate, 'A published Files contract was removed.');
                $diff = new Process(['oasdiff', 'breaking', '--fail-on', 'ERR', $old, $candidate], self::ROOT);
                $diff->mustRun();
                self::assertSame(0, $diff->getExitCode());
            }
        } finally {
            if (is_dir($base)) {
                (new Filesystem())->deleteDirectory($base);
            }
        }
    }

    private static function document(string $prefix): array
    {
        return Yaml::parseFile(self::ROOT.'/contracts/api/v1/files/'.$prefix.'.openapi.yaml');
    }

    private static function operations(array $document): array
    {
        $operations = [];
        foreach ($document['paths'] as $path => $item) {
            foreach (array_intersect_key($item, array_flip(self::METHODS)) as $method => $operation) {
                $operations[strtoupper($method).' '.$path] = $operation;
            }
        }

        return $operations;
    }

    private static function assertLocalReferencesResolve(array $document, array $node): void
    {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                self::assertLocalReferencesResolve($document, $value);
            } elseif ($key === '$ref') {
                self::assertStringStartsWith('#/', $value);
                $target = $document;
                foreach (explode('/', substr($value, 2)) as $segment) {
                    $name = str_replace(['~1', '~0'], ['/', '~'], $segment);
                    self::assertArrayHasKey($name, $target, $value);
                    $target = $target[$name];
                }
            }
        }
    }
}
