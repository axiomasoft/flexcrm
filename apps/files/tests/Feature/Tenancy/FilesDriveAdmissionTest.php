<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\Tenancy;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestResourceGuard;
use FlexCrm\Files\FilesDriveAdmission;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\Routing;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;

final class FilesDriveAdmissionTest extends TestCase
{
    public function testExtendedRouteMapAndSignedQueryRejectAdjacentClaims(): void
    {
        $node = UuidV7::generate();
        $revision = UuidV7::generate();
        $file = '/api/vaulter/v1/files/'.$node;
        $path = '/api/vaulter/v1/nodes/'.$node;
        $inspector = '/api/v1/files/nodes/'.$node.'/inspector';
        foreach ([
            ['GET', $inspector, FilesDrivePrincipal::READ],
            ['POST', '/api/v1/files/nodes/'.$node.'/resolve-pointer', FilesDrivePrincipal::READ],
            ['GET', '/api/v1/files/nodes/'.$node.'/resolve-pointer', null],
            ['PATCH', $file.'/revisions/'.$revision, FilesDrivePrincipal::WRITE],
            ['PATCH', '/api/vaulter/v1/documents/'.$node.'/revisions/'.$revision, FilesDrivePrincipal::WRITE],
            ['DELETE', $file.'/revisions/'.$revision, null],
            ['POST', '/internal/v1/files/nodes/resolve-pointer', FilesDrivePrincipal::READ],
            ['POST', '/internal/v1/files/revisions/retain', FilesDrivePrincipal::WRITE],
            ['GET', $path.'/abilities', FilesDrivePrincipal::READ],
            ['POST', $path.'/abilities', null],
            ['HEAD', $path.'/abilities', null],
            ['GET', $path.'/abilities/extra', null],
            ['GET', $file.'/revisions/'.$revision.'/download', FilesDrivePrincipal::READ],
            ['POST', $file.'/revisions', FilesDrivePrincipal::WRITE],
            ['POST', $path.'/grants', FilesDrivePrincipal::WRITE],
            ['DELETE', $path.'/grants/'.$revision, FilesDrivePrincipal::WRITE],
            ['POST', $path.'/shares', FilesDrivePrincipal::PUBLISH],
            ['DELETE', $path.'/shares/'.$revision, FilesDrivePrincipal::PUBLISH],
            ['POST', '/api/v1/files/nodes/'.$node.'/move-preview', FilesDrivePrincipal::WRITE],
            ['POST', '/api/v1/files/nodes/'.$node.'/move-confirmed', FilesDrivePrincipal::WRITE],
            ['POST', $path.'/move', null],
            ['GET', $file.'/revisions/bad/download', null],
            ['HEAD', $file.'/revisions/'.$revision.'/download', null],
            ['PATCH', $path.'/shares/'.$revision, null],
            ['PUT', $path.'/grants/'.$revision, null],
        ] as [$method, $route, $capability]) {
            self::assertSame($capability, FilesDriveAdmission::capability($method, $route));
        }
        foreach ([
            ['GET', $inspector, true],
            ['GET', $path.'/abilities', true],
            ['GET', '/api/v1/files/recent', true],
            ['GET', '/api/v1/files/drive-page', true],
            ['GET', '/api/vaulter/v1/drives/'.$node.'/trash', true],
            ['GET', $path, false],
            ['GET', $file.'/download', false],
            ['GET', $file.'/revisions/'.$revision.'/download', false],
            ['POST', $file.'/revisions', true],
            ['POST', $file.'/revisions/'.$revision.'/restore', true],
            ['PATCH', $path, true],
            ['PUT', $path.'/star', true],
            ['DELETE', $path.'/star', true],
            ['POST', $path.'/move', false],
            ['POST', $path.'/grants', false],
            ['POST', $path.'/shares', false],
            ['POST', '/api/v1/files/uploads/tus', false],
        ] as [$method, $route, $projection]) {
            self::assertSame($projection, FilesDriveAdmission::isCreateProjection($method, $route));
        }
        $request = Request::create($inspector.'?sections[]=properties&sections[]=access');
        self::assertSame(['properties', 'access'], FilesDriveAdmission::validateNewQuery($request, 'GET', $inspector));
        foreach ([$inspector.'?sections[]=unknown', $inspector.'?sections[]=properties&cursor=other',
            $file.'/revisions/'.$revision.'/download?other=1', $path.'/abilities?explain=view', $path.'/abilities?other=1'] as $uri) {
            $request = Request::create($uri);
            try {
                FilesDriveAdmission::validateNewQuery($request, 'GET', $request->getPathInfo());
                self::fail('Accepted an unrelated projection');
            } catch (\Tenant\Exceptions\Context\ContextDenied) {
                self::assertTrue(true);
            }
        }
        $abilities = $path.'/abilities';
        $request = Request::create($abilities);
        self::assertNull(FilesDriveAdmission::validateNewQuery($request, 'GET', $abilities));
        foreach ([
            Request::create($abilities, 'GET', content: '{"explain":"view"}'),
            Request::create($abilities, 'GET', files: ['unexpected' => new \Illuminate\Http\UploadedFile(__FILE__, 'unexpected.txt', 'text/plain', null, true)]),
        ] as $invalid) {
            try {
                FilesDriveAdmission::validateNewQuery($invalid, 'GET', $abilities);
                self::fail('Accepted body or file on ability read');
            } catch (\Tenant\Exceptions\Context\ContextDenied) {
                self::assertTrue(true);
            }
        }
        $tus = '/api/v1/files/uploads/tus';
        $request = Request::create($tus, 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['driveId' => $revision], JSON_THROW_ON_ERROR));
        FilesDriveAdmission::validateNewBody($request, 'POST', $tus);
        $request = Request::create($tus, 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['driveId' => $revision, 'nodeId' => $node], JSON_THROW_ON_ERROR));
        $this->expectException(\Tenant\Exceptions\Context\ContextDenied::class);
        FilesDriveAdmission::validateNewBody($request, 'POST', $tus);
    }

    public function testSignedAiTurnIsClosedRecursively(): void
    {
        $path = '/api/v1/docs/'.UuidV7::generate().'/ai/sessions/'.UuidV7::generate().'/messages';
        $request = static fn (string $body) => Request::create($path, 'POST', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => 'm1',
        ], content: $body);
        $valid = $request('{"message_id":"m1","content":" текст ","document_text":"","selection":{"excerpt":" x "}}');
        self::assertTrue(\FlexCrm\Files\ContextBoundaryServiceProvider::preserveSignedPayload($valid));
        self::assertFalse(\FlexCrm\Files\ContextBoundaryServiceProvider::preserveSignedPayload(Request::create(
            $path.'/other', 'POST', server: ['CONTENT_TYPE' => 'application/json'],
        )));
        FilesDriveAdmission::validateNewBody($valid, 'POST', $path);
        foreach ([
            '{"message_id":"m2","content":"x"}',
            '{"message_id":"m1","content":"x","selection":{"excerpt":"x","actor":"fake"}}',
            '{"message_id":"m1","content":"x","outline":[{"role":"fake"}]}',
            '{"message_id":"m1","content":"x","content":"y"}',
        ] as $body) {
            try {
                FilesDriveAdmission::validateNewBody($request($body), 'POST', $path);
            } catch (\Tenant\Exceptions\Context\ContextDenied|\FlexChassis\Wire\Jcs\DuplicateJsonKeyException) {
                self::assertTrue(true);
                continue;
            }
            self::fail('Accepted malformed chat turn');
        }
    }

    public function testEditorRoutesAndQueriesAreClosed(): void
    {
        $node = UuidV7::generate();
        $pin = UuidV7::generate();
        $docs = '/api/v1/docs/'.$node;
        $sheets = '/api/v1/sheets/'.$node;
        foreach ([
            ['GET', $docs.'/revision-state', FilesDrivePrincipal::READ],
            ['GET', $docs.'/history-edits', FilesDrivePrincipal::READ],
            ['GET', $docs.'/revision-pins', FilesDrivePrincipal::READ],
            ['POST', $docs.'/history-edits', null],
            ['GET', $docs.'/ai/providers', FilesDrivePrincipal::READ],
            ['GET', $docs.'/ai/sessions', FilesDrivePrincipal::READ],
            ['POST', $docs.'/ai/sessions', FilesDrivePrincipal::WRITE],
            ['GET', $docs.'/ai/sessions/'.$pin, FilesDrivePrincipal::READ],
            ['PATCH', $docs.'/ai/sessions/'.$pin, FilesDrivePrincipal::WRITE],
            ['DELETE', $docs.'/ai/sessions/'.$pin, FilesDrivePrincipal::WRITE],
            ['POST', $docs.'/ai/sessions/'.$pin.'/archive', FilesDrivePrincipal::WRITE],
            ['POST', $docs.'/ai/sessions/'.$pin.'/unarchive', FilesDrivePrincipal::WRITE],
            ['POST', $docs.'/ai/sessions/'.$pin.'/messages', FilesDrivePrincipal::WRITE],
            ['GET', $docs.'/ai/sessions/'.$pin.'/rules', FilesDrivePrincipal::READ],
            ['POST', $docs.'/ai/sessions/'.$pin.'/rules', FilesDrivePrincipal::WRITE],
            ['POST', $docs.'/ai/sessions/'.$pin.'/proposals/msg-1/confirm', FilesDrivePrincipal::WRITE],
            ['POST', $docs.'/ai/sessions/'.$pin.'/proposals/msg-1/reject', FilesDrivePrincipal::WRITE],
            ['POST', $docs.'/collab-token', FilesDrivePrincipal::READ],
            ['GET', $docs.'/comments', FilesDrivePrincipal::READ],
            ['POST', $docs.'/comments', FilesDrivePrincipal::WRITE],
            ['PUT', $docs.'/comments/'.$pin.'/resolution', FilesDrivePrincipal::WRITE],
            ['PUT', $docs.'/revision-pins/'.$pin, FilesDrivePrincipal::WRITE],
            ['POST', $docs.'/docx/export', FilesDrivePrincipal::READ],
            ['POST', $docs.'/docx/import', FilesDrivePrincipal::WRITE],
            ['GET', $docs.'/docx/jobs/'.$pin.'/artifact', FilesDrivePrincipal::READ],
            ['GET', $sheets.'/projection', FilesDrivePrincipal::READ],
            ['POST', $sheets.'/commands', FilesDrivePrincipal::WRITE],
            ['POST', $sheets.'/collab-token', FilesDrivePrincipal::WRITE],
            ['POST', '/api/vaulter/v1/drives/'.$node.'/documents', FilesDrivePrincipal::WRITE],
            ['GET', '/api/vaulter/v1/documents/'.$node.'/revisions', FilesDrivePrincipal::READ],
            ['GET', '/api/vaulter/v1/documents/'.$node.'/revisions/'.$pin, FilesDrivePrincipal::READ],
            ['GET', '/api/vaulter/v1/documents/'.$node.'/revisions/'.$pin.'/restore', null],
            ['POST', '/api/vaulter/v1/documents/'.$node.'/revisions/'.$pin, null],
            ['POST', $docs.'/revision-state', null],
            ['DELETE', $docs.'/revision-pins/'.$pin, null],
            ['GET', $docs.'/other', null],
            ['POST', '/api/v1/sheets/workbooks/'.$node.'/commands', null],
        ] as [$method, $path, $capability]) {
            self::assertSame($capability, FilesDriveAdmission::capability($method, $path));
            self::assertFalse(FilesDriveAdmission::isCreateProjection($method, $path));
        }
        foreach ([$docs.'/revision-state?revisionId='.$pin, $sheets.'/projection?sheet_id=main&range=A1%3AB2&limit=2'] as $uri) {
            $request = Request::create($uri);
            self::assertNull(FilesDriveAdmission::validateNewQuery($request, 'GET', $request->getPathInfo()));
        }
        foreach (['/api/vaulter/v1/documents/'.$node.'/revisions/'.$pin.'?cursor=abc', $docs.'/revision-state?revisionId=bad', $docs.'/revision-state?revisionId='.$pin.'&revisionId='.$node,
            $docs.'/revision-state?pin='.$pin, $sheets.'/projection?sheet_id=main&range=A1&other=1'] as $uri) {
            $request = Request::create($uri);
            try {
                FilesDriveAdmission::validateNewQuery($request, 'GET', $request->getPathInfo());
                self::fail('Accepted unrelated editor query');
            } catch (\Tenant\Exceptions\Context\ContextDenied) {
                self::assertTrue(true);
            }
        }
        $request = Request::create($docs.'/collab-token', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"mode":"write"}');
        $this->expectException(\Tenant\Exceptions\Context\ContextDenied::class);
        FilesDriveAdmission::validateNewBody($request, 'POST', $request->getPathInfo());
    }

    public function testTwoKernelsAndLocalFenceBeforeCollectionRead(): void
    {
        $previous = Container::getInstance();
        $origin = getenv('FLEXCRM_CRM_WIRE_ORIGIN');
        $ca = getenv('FLEXCRM_CRM_WIRE_CA');
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', <<<'PHP'
            require 'tools/vendor/autoload.php';
            (new PHPUnit\TextUI\Configuration\Builder())->build(['phpunit', '--no-configuration']);
            require 'apps/crm/vendor/autoload.php';
            require 'apps/crm/tests/Feature/Tenancy/FilesDriveAdmissionTest.php';
            FlexCrm\Tests\CrmCore\Feature\Tenancy\FilesDriveAdmissionTest::serve();
            PHP], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes, dirname(__DIR__, 5),
            array_replace(getenv(), [
                'DB_USERNAME' => 'crm_core_runtime', 'DB_PASSWORD' => getenv('FLEXCRM_DB_PASSWORD_CRM_CORE_RUNTIME'),
                'TEST_SERVICE_PATH' => dirname(__DIR__, 5).'/apps/crm',
                'FLEXCRM_TEST_FILES_EXTENDED_READ' => '1',
                'FLEXCRM_TEST_FILES_EXTENDED_WRITE' => '1',
                'FLEXCRM_TEST_FILES_UPLOAD_AUTHORITIES' => '1',
                'TEST_FRAMEWORK_AUTOLOAD' => dirname(__DIR__, 5).'/apps/crm/vendor/autoload.php',
                'APP_PACKAGES_CACHE' => getenv('APP_PACKAGES_CACHE').'.crm',
                'APP_SERVICES_CACHE' => getenv('APP_SERVICES_CACHE').'.crm',
            ]));
        try {
            $fixture = json_decode(fgets($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
            $database = $fixture['database'];
            $guard = TestGuardConfig::forPrefix('flexcrm');
            $host = getenv('TEST_PGHOST');
            self::assertIsString($host);
            $guard->assertEnvironmentAndHost($host);
            $port = filter_var(getenv('TEST_PGPORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            self::assertIsInt($port);
            $catalog = (new PostgresAdmin($host, (string) $port, getenv('TEST_PGMAINTENANCE_DB'),
                getenv('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: ''))->catalog();
            $owned = (new TestResourceGuard($guard, $catalog))->assertOwnedDestructiveTarget($database);
            self::assertSame('account', $owned['kind']);
            putenv('FLEXCRM_CRM_WIRE_ORIGIN='.$fixture['origin']);
            putenv('FLEXCRM_CRM_WIRE_CA='.$fixture['mount'].'/ca.pem');
            $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
            $kernel = $app->make(Kernel::class);
            $kernel->bootstrap();
            $app['config']->set([
                'runtime.tenant_binding' => $fixture['binding'], 'files.wire_key_directory' => $fixture['mount'],
                'database.connections.pgsql.url' => null,
                'database.connections.pgsql.host' => $host,
                'database.connections.pgsql.port' => $port,
                'database.connections.pgsql.database' => $database,
            ]);
            $app['db']->purge('pgsql');
            $identity = $app['db']->connection('pgsql')->getPdo()->query(<<<'SQL'
                SELECT current_database() AS database_name, session_user AS runtime_role, oid
                FROM pg_catalog.pg_database WHERE datname = current_database()
                SQL)->fetch(\PDO::FETCH_ASSOC);
            self::assertSame($database, $identity['database_name'] ?? null);
            self::assertSame('office_files_runtime', $identity['runtime_role'] ?? null);
            self::assertSame($owned['oid'], (int) ($identity['oid'] ?? 0));
            self::assertTrue($kernel->hasMiddleware(FilesDriveAdmission::class));
            $observed = [];
            $app['events']->listen(Routing::class, function (Routing $event) use ($app, &$observed, $fixture): void {
                [$scope, $principal] = RequireFilesScope::resolve($event->request);
                self::assertInstanceOf(FilesDrivePrincipal::class, $principal);
                self::assertSame($fixture['company'], $scope->scopeId);
                self::assertSame($fixture['role'], $scope->activeRoleId);
                self::assertSame([$scope->scopeId], $scope->visibleScopeIds);
                self::assertTrue($principal->can(FilesDrivePrincipal::READ));
                self::assertFalse($principal->can('files.objects.read'));
                self::assertFalse($principal->can('office_files.company_drive.write'));
                $db = $app['db']->connection('pgsql');
                self::assertSame(0, $db->transactionLevel());
                try {
                    $principal->assertCurrent($db);
                    self::fail('Accepted an unscoped connection');
                } catch (AccessDeniedHttpException) {
                    self::assertSame(0, $db->transactionLevel());
                }
                self::assertFalse($principal->mayAdvertiseCreate());
                self::assertFalse($principal->can(FilesDrivePrincipal::WRITE));
                self::assertFalse($principal->can(FilesDrivePrincipal::PERSONAL));
                self::assertCount(8, $principal->versions);
                self::assertNull($scope->activeRoleSlug);
                $observed[] = $principal;
                $app->make(OfficeFilesTransactionContext::class)->run($db, $scope, static function (Connection $tx) use ($principal, $db): void {
                    self::assertSame($db->getRawPdo(), $tx->getRawPdo());
                    self::assertSame('office_files_runtime', $tx->scalar('SELECT session_user', [], false));
                    self::assertSame($principal->scope->scopeId, $tx->scalar("SELECT current_setting('vaulter.tenant_id')", [], false));
                    self::assertFalse($tx->scalar("SELECT has_table_privilege(session_user, 'access.roles', 'SELECT')", [], false));
                    $principal->assertCurrent($tx);
                });
            });
            $make = static fn (string $method = 'GET'): Request => Request::create('/api/v1/drives?per_page=1', $method, server: [
                'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$fixture['assertion'],
                'HTTP_FLEXCRM_COMPANY_ID' => $fixture['company'], 'HTTP_FLEXCRM_ACTIVE_ROLE' => $fixture['role'],
            ]);
            $clean = static function (Request $request) use ($app): void {
                self::assertFalse($request->attributes->has(ScopeContext::class));
                self::assertFalse($request->attributes->has(FilesDrivePrincipal::class));
                self::assertFalse($request->attributes->has(CellHttpTenantAdmission::SELECTION_ATTRIBUTE));
                self::assertSame(ContextKind::Missing, $app->make(TenantRuntime::class)->current()->kind);
                self::assertSame(0, $app['db']->connection('pgsql')->transactionLevel());
            };

            self::assertSame(403, $kernel->handle($make('POST'))->getStatusCode());
            $request = $make();
            fwrite($pipes[0], "admit\n");
            $response = $kernel->handle($request);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('application/json', $response->headers->get('Content-Type'));
            self::assertSame(['data' => [], 'meta' => ['next_cursor' => null, 'per_page' => 1]],
                json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
            $clean($request);
            self::assertCount(1, $observed);
            self::assertFalse($observed[0]->can(FilesDrivePrincipal::READ));

            foreach (['replay', 'tamper', 'wrong-company', 'wrong-role', 'preview-wrong-route'] as $mode) {
                $request = $make();
                if ($mode === 'wrong-company') {
                    $request->headers->set('FlexCrm-Company-Id', UuidV7::generate());
                } elseif ($mode === 'wrong-role') {
                    $request->headers->set('FlexCrm-Active-Role', UuidV7::generate());
                }
                fwrite($pipes[0], $mode."\n");
                self::assertSame(403, $kernel->handle($request)->getStatusCode(), $mode);
                $clean($request);
                self::assertCount(1, $observed);
            }

            // The same live owner signs the exact historical path without giving a mutation capability.
            $node = UuidV7::generate();
            $revision = UuidV7::generate();
            $historical = '/api/vaulter/v1/files/'.$node.'/revisions/'.$revision.'/download';
            $request = Request::create($historical, 'GET', server: [
                'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$fixture['assertion'],
                'HTTP_FLEXCRM_COMPANY_ID' => $fixture['company'], 'HTTP_FLEXCRM_ACTIVE_ROLE' => $fixture['role'],
            ]);
            fwrite($pipes[0], "admit\n");
            $response = $app->make(FilesDriveAdmission::class)->handle($request, static function (Request $request) use ($app, $node, $revision): \Symfony\Component\HttpFoundation\Response {
                [$scope, $principal] = RequireFilesScope::resolve($request);
                self::assertTrue($principal->mayDownloadRevision($node, $revision));
                self::assertFalse($principal->mayDownloadCurrentNode($node));
                self::assertFalse($principal->mayProjectCreate());
                self::assertFalse($principal->mayDownloadRevision(UuidV7::generate(), $revision));
                self::assertFalse($principal->mayDownloadRevision($node, UuidV7::generate()));
                self::assertFalse($principal->can(FilesDrivePrincipal::WRITE));
                self::assertFalse($principal->can(FilesDrivePrincipal::PUBLISH));
                self::assertFalse($principal->mayAdvertiseCreate());
                self::assertCount(10, $principal->versions);
                $db = $app['db']->connection('pgsql');
                $app->make(OfficeFilesTransactionContext::class)->run($db, $scope, static function (Connection $tx) use ($principal): void {
                    $principal->assertCurrent($tx);
                });
                $request->setMethod('POST');
                self::assertFalse($principal->mayDownloadRevision($node, $revision));
                $request->setMethod('GET');
                $request->headers->set('FlexCrm-Company-Id', UuidV7::generate());
                self::assertFalse($principal->mayDownloadRevision($node, $revision));

                return new \Symfony\Component\HttpFoundation\Response('', 204);
            });
            self::assertSame(204, $response->getStatusCode());
            $clean($request);

            $abilities = '/api/vaulter/v1/nodes/'.$node.'/abilities';
            $request = Request::create($abilities, 'GET', server: [
                'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$fixture['assertion'],
                'HTTP_FLEXCRM_COMPANY_ID' => $fixture['company'], 'HTTP_FLEXCRM_ACTIVE_ROLE' => $fixture['role'],
            ]);
            fwrite($pipes[0], "admit\n");
            $response = $app->make(FilesDriveAdmission::class)->handle($request, static function (Request $request): \Symfony\Component\HttpFoundation\Response {
                $principal = $request->user();
                self::assertTrue($principal->can(FilesDrivePrincipal::READ));
                self::assertFalse($principal->mayAdvertiseCreate());
                self::assertTrue($principal->mayProjectCreate());
                self::assertFalse($principal->can(FilesDrivePrincipal::WRITE));
                $request->query->set('explain', 'view');
                self::assertFalse($principal->mayProjectCreate());
                self::assertFalse($principal->can(FilesDrivePrincipal::READ));
                $request->query->remove('explain');

                return new \Symfony\Component\HttpFoundation\Response('', 204);
            });
            self::assertSame(204, $response->getStatusCode());
            $clean($request);

            $inspectorPath = '/api/v1/files/nodes/'.$node.'/inspector?sections[]=properties';
            $makeInspector = static fn (): Request => Request::create($inspectorPath, 'GET', server: [
                'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$fixture['assertion'],
                'HTTP_FLEXCRM_COMPANY_ID' => $fixture['company'], 'HTTP_FLEXCRM_ACTIVE_ROLE' => $fixture['role'],
            ]);
            $fullHints = ['properties', 'access', 'activity', 'preview', 'grants', 'shares', 'revisions', 'move', 'copy', 'trash',
                'revision_add', 'revision_restore', 'grant_add', 'grant_revoke', 'share_add', 'share_revoke'];
            foreach (['admit' => $fullHints, 'inspector-hints-absent' => ['properties'], 'create-projection-absent' => $fullHints] as $mode => $expected) {
                $request = $makeInspector();
                fwrite($pipes[0], $mode."\n");
                $response = $app->make(FilesDriveAdmission::class)->handle($request, static function (Request $request) use ($expected, $fullHints, $mode): \Symfony\Component\HttpFoundation\Response {
                    $principal = $request->user();
                    self::assertSame($expected, $principal->inspectorHints());
                    self::assertSame($expected === $fullHints, $principal->hasInspectorWriteHints());
                    self::assertFalse($principal->can(FilesDrivePrincipal::WRITE));
                    self::assertFalse($principal->can(FilesDrivePrincipal::PUBLISH));
                    self::assertFalse($principal->mayAdvertiseCreate());
                    self::assertSame($mode !== 'create-projection-absent', $principal->mayProjectCreate());
                    $request->query->set('sections', ['access']);
                    self::assertFalse($principal->mayProjectCreate());
                    self::assertSame([], $principal->inspectorHints());
                    self::assertFalse($principal->hasInspectorWriteHints());

                    return new \Symfony\Component\HttpFoundation\Response('', 204);
                });
                self::assertSame(204, $response->getStatusCode());
                $clean($request);
            }
            foreach (['inspector-hints-unknown', 'inspector-hints-duplicate', 'inspector-hints-out-of-order',
                'inspector-hints-object', 'inspector-hints-empty-object', 'inspector-hints-other-route'] as $mode) {
                $request = $mode === 'inspector-hints-other-route' ? $make() : $makeInspector();
                fwrite($pipes[0], $mode."\n");
                $response = $app->make(FilesDriveAdmission::class)->handle($request, static function (): never {
                    self::fail('Accepted unrelated or malformed signed inspector hints');
                });
                self::assertSame(403, $response->getStatusCode());
                $clean($request);
            }

            foreach (['create-projection-type', 'create-projection-other-route', 'create-projection-legacy'] as $mode) {
                $request = match ($mode) {
                    'create-projection-type' => $makeInspector(),
                    'create-projection-other-route' => $make(),
                    'create-projection-legacy' => Request::create('/api/vaulter/v1/nodes/'.$node, 'GET', server: [
                        'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$fixture['assertion'],
                        'HTTP_FLEXCRM_COMPANY_ID' => $fixture['company'], 'HTTP_FLEXCRM_ACTIVE_ROLE' => $fixture['role'],
                    ]),
                };
                fwrite($pipes[0], $mode."\n");
                $response = $app->make(FilesDriveAdmission::class)->handle($request, static function (): never {
                    self::fail('Accepted unrelated or malformed create projection');
                });
                self::assertSame(403, $response->getStatusCode());
                $clean($request);
            }

            $docs = '/api/v1/docs/'.$node.'/collab-token';
            foreach (['admit' => FilesDrivePrincipal::WRITE, 'revision-only' => FilesDrivePrincipal::READ] as $mode => $capability) {
                $request = Request::create($docs, 'POST', server: [
                    'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$fixture['assertion'],
                    'HTTP_FLEXCRM_COMPANY_ID' => $fixture['company'], 'HTTP_FLEXCRM_ACTIVE_ROLE' => $fixture['role'],
                    'CONTENT_TYPE' => 'application/json',
                ], content: '{}');
                fwrite($pipes[0], $mode."\n");
                $response = $app->make(FilesDriveAdmission::class)->handle($request, static function (Request $request) use ($capability): \Symfony\Component\HttpFoundation\Response {
                    $principal = $request->user();
                    self::assertTrue($principal->can($capability));
                    self::assertSame($capability === FilesDrivePrincipal::WRITE, $principal->seatPoolEpoch !== null);
                    self::assertFalse($principal->mayProjectCreate());
                    self::assertSame([], $principal->inspectorHints());
                    self::assertFalse($principal->can(FilesDrivePrincipal::PUBLISH));

                    return new \Symfony\Component\HttpFoundation\Response('', 204);
                });
                self::assertSame(204, $response->getStatusCode());
                $clean($request);
            }

            // The signed multipart proof commits the bytes and exact file object, not an empty raw body.
            $temporary = tempnam(sys_get_temp_dir(), 'files-revision-');
            self::assertIsString($temporary);
            try {
                file_put_contents($temporary, 'original');
                $file = new \Illuminate\Http\UploadedFile($temporary, 'revision.txt', 'text/plain', null, true);
                $request = Request::create('/api/vaulter/v1/files/'.$node.'/revisions', 'POST', files: ['file' => $file], server: [
                    'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$fixture['assertion'],
                    'HTTP_FLEXCRM_COMPANY_ID' => $fixture['company'], 'HTTP_FLEXCRM_ACTIVE_ROLE' => $fixture['role'],
                    'CONTENT_TYPE' => 'multipart/form-data; boundary=fixture', 'HTTP_IF_MATCH' => '"node-sequence"',
                ]);
                fwrite($pipes[0], "admit\n");
                $response = $app->make(FilesDriveAdmission::class)->handle($request, static function (Request $request) use ($app, $node, $file, $temporary): \Symfony\Component\HttpFoundation\Response {
                    [$scope, $principal] = RequireFilesScope::resolve($request);
                    self::assertTrue($principal->mayUploadRevision($node));
                    self::assertTrue($principal->mayProjectCreate());
                    self::assertFalse($principal->mayUploadRevision(UuidV7::generate()));
                    self::assertFalse($principal->can(FilesDrivePrincipal::READ));
                    self::assertGreaterThan(0, $principal->seatPoolEpoch);
                    $db = $app['db']->connection('pgsql');
                    self::assertSame(0, $db->transactionLevel());
                    $stream = $principal->revisionUploadStream($request);
                    self::assertSame('original', stream_get_contents($stream));
                    $app->make(OfficeFilesTransactionContext::class)->run($db, $scope, static function (Connection $tx) use ($principal): void {
                        $principal->assertCurrent($tx);
                    });
                    $request->headers->set('If-Match', '"other-sequence"');
                    self::assertFalse($principal->mayUploadRevision($node));
                    $request->headers->set('If-Match', '"node-sequence"');
                    $request->request->set('keep_forever', true);
                    self::assertFalse($principal->mayUploadRevision($node));
                    $request->request->remove('keep_forever');
                    $request->files->set('file', new \Illuminate\Http\UploadedFile($temporary, 'revision.txt', 'text/plain', null, true));
                    self::assertFalse($principal->mayUploadRevision($node));
                    $request->files->set('file', $file);
                    self::assertTrue($principal->mayUploadRevision($node));
                    file_put_contents($temporary, 'modified');
                    try {
                        $principal->revisionUploadStream($request);
                        self::fail('Accepted changed uploaded bytes');
                    } catch (AccessDeniedHttpException) {
                        self::assertSame(0, $db->transactionLevel());
                    }
                    rewind($stream);
                    self::assertSame('original', stream_get_contents($stream));

                    return new \Symfony\Component\HttpFoundation\Response('', 204);
                });
                self::assertSame(204, $response->getStatusCode());
                $clean($request);

                // An explicit grant to upload a revision does not imply creating a new node.
                $file = new \Illuminate\Http\UploadedFile($temporary, 'revision.txt', 'text/plain', null, true);
                $request = Request::create('/api/vaulter/v1/files/'.$node.'/revisions', 'POST', files: ['file' => $file], server: [
                    'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$fixture['assertion'],
                    'HTTP_FLEXCRM_COMPANY_ID' => $fixture['company'], 'HTTP_FLEXCRM_ACTIVE_ROLE' => $fixture['role'],
                    'CONTENT_TYPE' => 'multipart/form-data; boundary=fixture', 'HTTP_IF_MATCH' => '"node-sequence"',
                ]);
                fwrite($pipes[0], "revision-only\n");
                $response = $app->make(FilesDriveAdmission::class)->handle($request, static function (Request $request) use ($node): \Symfony\Component\HttpFoundation\Response {
                    $principal = $request->user();
                    self::assertTrue($principal->mayUploadRevision($node));
                    self::assertFalse($principal->mayProjectCreate());
                    self::assertFalse($principal->mayAdvertiseCreate());
                    self::assertSame('modified', stream_get_contents($principal->revisionUploadStream($request)));

                    return new \Symfony\Component\HttpFoundation\Response('', 204);
                });
                self::assertSame(204, $response->getStatusCode());
                $clean($request);
            } finally {
                unlink($temporary);
            }

            $request = $make();
            $auth = $app['auth']->userResolver();
            fwrite($pipes[0], "throw\n");
            try {
                $app->make(FilesDriveAdmission::class)->handle($request, static function (Request $request): never {
                    self::assertTrue($request->user()->can(FilesDrivePrincipal::READ));
                    throw new RuntimeException('downstream');
                });
                self::fail('Downstream exception swallowed');
            } catch (RuntimeException $error) {
                self::assertSame('downstream', $error->getMessage());
            }
            self::assertNull($request->user());
            self::assertSame($auth, $app['auth']->userResolver());
            $clean($request);

            // Each owner-side change happens after signing and before delivery to Files.
            $count = count($observed);
            foreach (['lock', 'session', 'access', 'scope', 'hierarchy', 'policy', 'revoke', 'after-revoke'] as $mode) {
                $request = $make();
                fwrite($pipes[0], $mode."\n");
                self::assertSame(403, $kernel->handle($request)->getStatusCode(), $mode);
                $clean($request);
                if ($mode !== 'after-revoke') {
                    ++$count;
                }
                self::assertCount($count, $observed, $mode);
            }
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            $exit = proc_close($process);
            putenv($origin === false ? 'FLEXCRM_CRM_WIRE_ORIGIN' : 'FLEXCRM_CRM_WIRE_ORIGIN='.$origin);
            putenv($ca === false ? 'FLEXCRM_CRM_WIRE_CA' : 'FLEXCRM_CRM_WIRE_CA='.$ca);
            HandleExceptions::flushState($this);
            Container::setInstance($previous);
        }
        self::assertSame(0, $exit);
    }
}
