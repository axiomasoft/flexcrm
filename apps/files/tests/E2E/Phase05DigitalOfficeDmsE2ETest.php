<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\E2E;

use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\LaravelDestructiveGuard;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\DocumentVault\Infrastructure\Storage\S3ConditionalPutProbe;
use GuzzleHttp\Client;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Component\Process\Process;
use Vaulter\Collaboration\CollaborationCallResolver;
use Vaulter\Collaboration\Configuration\CollaborationOptions;

#[Group('p57-live')]
final class Phase05DigitalOfficeDmsE2ETest extends ServiceComponentTestCase
{
    private Client $files;

    protected function setUp(): void
    {
        parent::setUp();
        $origin = self::origin('FILES_E2E_ORIGIN');
        $this->files = new Client([
            'base_uri' => $origin,
            'http_errors' => false,
            'allow_redirects' => false,
            'connect_timeout' => 3,
            'timeout' => 75,
            'headers' => ['Accept' => 'application/json'],
        ]);
    }

    public function testClamAvMeetsTheProductionScannerFloor(): void
    {
        $endpoint = $this->app->make('config')->get('files-vaulter.clamav_socket');
        self::assertIsString($endpoint);
        self::assertStringStartsWith('unix:///', $endpoint);
        $socket = stream_socket_client($endpoint, timeout: 2);
        self::assertIsResource($socket);
        try {
            stream_set_timeout($socket, 2);
            self::assertSame(9, fwrite($socket, "zVERSION\0"));
            $version = stream_get_line($socket, 512, "\0");
            self::assertIsString($version);
            self::assertSame(1, preg_match('/\AClamAV (\d+\.\d+\.\d+)/', $version, $parts));
            self::assertTrue(version_compare($parts[1], '1.5.5', '>='));
        } finally {
            fclose($socket);
        }
    }

    public function testDocxExportAndReimportPreserveTheFixtureText(): void
    {
        $node = self::uuid(self::setting('FILES_E2E_DOCX_SOURCE_ID'));
        $probe = new FilesDocxRoundTripProbe($this->files, self::setting('FILES_E2E_PRO_TOKEN'));

        $probe->verify($node, self::setting('FILES_E2E_DOCX_EXPECTED_TEXT'));
    }

    public function testCleanTusUploadReplaysAndStreamsAcrossTheEncryptionSegmentBoundary(): void
    {
        self::assertSame('office_files_runtime', $this->runtimeConnection()->scalar('SELECT current_user'));
        self::assertTrue(extension_loaded('sodium'));
        $this->app->make(S3ConditionalPutProbe::class)->verify();

        $content = str_repeat("FlexCRM acceptance fixture\n", 215_000).random_bytes(16);
        self::assertGreaterThan(5 * 1024 * 1024, strlen($content));
        $upload = $this->stageAndAppend($content, 'p57-'.Str::uuid7().'.txt');
        $key = 'p57:'.Str::uuid7();
        $first = $this->complete($upload, $key);
        $receipt = self::decodeFilesResponse($first, 200);
        self::assertSame($receipt, self::decodeFilesResponse($this->complete($upload, $key), 200));
        $id = self::uuid($receipt['node_id'] ?? null);
        self::uuid($receipt['revision_id'] ?? null);

        $grant = $this->issueGrant($id);
        $start = (4 * 1024 * 1024) - 25;
        $end = $start + 90;
        $range = $this->callFiles('GET', '/api/v1/files/stream/'.rawurlencode($grant), headers: ['Range' => "bytes={$start}-{$end}"]);
        self::assertSame(206, $range->getStatusCode());
        self::assertSame("bytes {$start}-{$end}/".strlen($content), $range->getHeaderLine('Content-Range'));
        self::assertSame(substr($content, $start, $end - $start + 1), (string) $range->getBody());
        self::assertStringContainsString('no-store', $range->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $range->getHeaderLine('X-Content-Type-Options'));

        $other = $this->callFiles('GET', '/api/v1/files/stream/'.rawurlencode($grant), token: 'FILES_E2E_OTHER_COMPANY_TOKEN');
        self::assertContains($other->getStatusCode(), [403, 404]);
        self::assertSame(422, $this->callFiles('GET', "/api/v1/files/{$id}/stream?ttl=301")->getStatusCode());
    }

    public function testClamAvRefusesEicarBeforeAnUploadCanBeCommitted(): void
    {
        $eicar = 'X5O!P%@AP[4\\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
        $id = $this->stageAndAppend($eicar, 'p57-'.Str::uuid7().'.txt');
        $failure = $this->complete($id, 'p57-eicar:'.Str::uuid7());
        self::assertStringStartsWith('application/problem+json', $failure->getHeaderLine('Content-Type'));
        self::assertSame('malware_detected', self::decodeFilesResponse($failure, 422)['error_code'] ?? null);
    }

    public function testRuntimeAndWorkerConnectionsCannotBypassRls(): void
    {
        $runtime = $this->runtimeConnection();
        PostgresIdentity::verify($runtime->getPdo(), $runtime->getDatabaseName(), 'office_files_runtime', restricted: true);
        $name = 'phase05_e2e_worker';
        $config = $runtime->getConfig();
        $config['url'] = null;
        $config['username'] = 'office_files_worker';
        $config['password'] = self::setting('FILES_WORKER_TEST_PASSWORD');
        unset($config['read'], $config['write'], $config['name']);
        $this->app->make('config')->set('database.connections.'.$name, $config);
        $manager = $this->app->make(DatabaseManager::class);
        $worker = $manager->connection($name);
        try {
            $this->app->make(LaravelDestructiveGuard::class)->assertOwned($worker);
            PostgresIdentity::verify($worker->getPdo(), $worker->getDatabaseName(), 'office_files_worker', restricted: true);
            foreach ([$runtime, $worker] as $db) {
                self::assertSame(0, $db->transactionLevel());
                $settings = $db->selectOne(<<<'SQL'
                    SELECT NULLIF(current_setting('flexcrm.company_id', true), '') AS company,
                           NULLIF(current_setting('vaulter.tenant_id', true), '') AS tenant
                    SQL);
                self::assertNull($settings->company);
                self::assertNull($settings->tenant);
                $statement = $db->getPdo()->query('SELECT count(*) FROM files.v_nodes');
                self::assertNotFalse($statement);
                self::assertSame(0, (int) $statement->fetchColumn());
            }
        } finally {
            $manager->purge($name);
        }
    }

    public function testActiveHoldBlocksTheFourRestDeletionPaths(): void
    {
        $drive = self::uuid(self::setting('FILES_E2E_HOLD_DRIVE_ID'));
        $node = self::uuid(self::setting('FILES_E2E_HOLD_FILE_ID'));
        $trashed = self::uuid(self::setting('FILES_E2E_HOLD_TRASHED_ID'));
        $revision = self::uuid(self::setting('FILES_E2E_HOLD_OLD_REVISION_ID'));
        $driveInfo = self::decodeFilesResponse($this->callFiles('GET', "/api/v1/drives/{$drive}"), 200);
        $nodeInfo = $this->callFiles('GET', "/api/v1/files/nodes/files/{$node}");
        self::assertSame(200, $nodeInfo->getStatusCode());

        $created = self::decodeFilesResponse($this->callFiles('POST', '/api/v1/legal-holds', [
            'drive_id' => $drive, 'target_type' => 'drive', 'target_id' => $drive,
            'basis_code' => 'fz402_art29',
            'hold_until' => now()->addYears(6)->startOfYear()->format(DATE_ATOM),
            'reporting_year' => now()->year, 'retention_years' => 5,
        ]), 201);
        self::uuid($created['data']['legal_hold_id'] ?? null);

        $cases = [
            "/api/v1/drives/{$drive}" => $driveInfo['data']['etag'] ?? null,
            "/api/v1/files/nodes/files/{$node}" => $nodeInfo->getHeaderLine('ETag'),
            "/api/v1/files/nodes/{$trashed}" => self::setting('FILES_E2E_HOLD_TRASHED_ETAG'),
            "/api/v1/files/{$node}/revisions/{$revision}" => self::setting('FILES_E2E_HOLD_OLD_REVISION_ETAG'),
        ];
        foreach ($cases as $path => $etag) {
            self::assertIsString($etag);
            self::assertNotSame('', $etag);
            $result = $this->callFiles('DELETE', $path, headers: [
                'Idempotency-Key' => 'p57-hold:'.Str::uuid7(),
                'If-Match' => $etag,
            ]);
            self::assertSame('legal_hold_active', self::decodeFilesResponse($result, 423)['error_code'] ?? null);
        }
    }

    public function testSheetProjectionCannotBeReadByAnotherCompany(): void
    {
        $sheet = self::uuid(self::setting('FILES_E2E_SHEET_ID'));
        $query = http_build_query(['sheet_id' => self::setting('FILES_E2E_SHEET_TAB'), 'range' => 'A1:B2']);
        $route = "/api/v1/sheets/{$sheet}/projection?{$query}";
        $visible = self::decodeFilesResponse($this->callFiles('GET', $route), 200);
        self::assertNotEmpty($visible['data']['ranges'] ?? []);
        $hidden = $this->callFiles('GET', $route, token: 'FILES_E2E_OTHER_COMPANY_TOKEN');
        self::assertContains($hidden->getStatusCode(), [403, 404]);
        self::assertArrayNotHasKey('data', self::decodeFilesResponse($hidden, $hidden->getStatusCode()));
    }

    public function testActiveRoleSwitchClosesBothLiveRoomsAndFencesAnOldAppend(): void
    {
        $node = self::uuid(self::setting('FILES_E2E_SWITCH_DOC_ID'));
        $sheet = self::uuid(self::setting('FILES_E2E_SWITCH_SHEET_ID'));
        $doc = self::decodeFilesResponse($this->callFiles('POST', "/api/v1/docs/{$node}/collab-token", token: 'FILES_E2E_SWITCH_TOKEN'), 201);
        $workbook = self::decodeFilesResponse($this->callFiles('POST', "/api/v1/sheets/{$sheet}/collab-token", token: 'FILES_E2E_SWITCH_TOKEN'), 201)['data'];
        $probe = new FilesRealtimeCloseProbe($doc, $workbook, dirname(__DIR__, 4));
        try {
            self::assertTrue($probe->awaitAdmission(), 'Both live rooms must be admitted before role switch.');
            $crm = new Client(['base_uri' => self::origin('FILES_E2E_CRM_ORIGIN'), 'timeout' => 5, 'http_errors' => false, 'allow_redirects' => false]);
            $role = self::uuid(self::setting('FILES_E2E_ACCOUNTANT_ROLE_ID'));
            $switch = $crm->post('/api/v1/auth/switch-role', [
                'headers' => [
                    'Accept' => 'application/json',
                    'Authorization' => 'Bearer '.self::setting('FILES_E2E_SWITCH_TOKEN'),
                    'FlexCrm-Active-Role' => self::uuid(self::setting('FILES_E2E_ADMIN_ROLE_ID')),
                    'Idempotency-Key' => 'p57-switch:'.Str::uuid7(),
                ],
                'json' => ['company_id' => self::uuid(self::setting('FILES_E2E_COMPANY_ID')), 'role_id' => $role],
            ]);
            $switched = self::decodeFilesResponse($switch, 200);
            self::assertSame($role, $switched['active_role_id']);
            self::assertSame('accountant', $switched['role_code']);
            self::assertTrue($probe->closedWithinFiveSeconds(), 'Both rooms must close with code 4403 after the role switch.');
        } finally {
            $probe->stop();
        }

        $body = json_encode(['room' => $doc['room'], 'payload' => 'AAA=', 'pv' => $doc['permissions_version']], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $secret = $this->app->make(CollaborationOptions::class)->hubWebhookSecret()->reveal();
        $stale = $this->files->post('/api/vaulter/v1/collaboration/hub/append', [
            'headers' => [
                'Authorization' => 'Bearer '.$doc['token'], 'Content-Type' => 'application/json',
                'X-Vaulter-Collab-Protocol' => '2', 'X-Vaulter-Collab-Timestamp' => (string) $timestamp,
                'X-Vaulter-Collab-Signature' => CollaborationCallResolver::signature($body, $secret, $timestamp),
            ],
            'body' => $body,
        ]);
        self::assertSame('STALE_PERMISSION_VERSION', self::decodeFilesResponse($stale, 409)['code'] ?? null);
    }

    public static function paidRoutes(): iterable
    {
        yield 'collaboration' => ['/api/v1/docs/%s/collab-token', 'FILES_E2E_SOLO_DOC_ID'];
        yield 'sheets' => ['/api/v1/sheets/%s/collab-token', 'FILES_E2E_SOLO_SHEET_ID'];
        yield 'templates' => ['/api/v1/templates/%s/render', 'FILES_E2E_SOLO_TEMPLATE_ID'];
    }

    #[DataProvider('paidRoutes')]
    public function testSoloSuperAdminCannotUseProFilesFeatures(string $uri, string $resource): void
    {
        $id = self::uuid(self::setting($resource));
        $route = sprintf($uri, $id);
        // Keep the paid and solo fixture inputs identical to distinguish tariff denial from validation.
        $body = $resource === 'FILES_E2E_SOLO_TEMPLATE_ID' ? $this->renderRequest('FILES_E2E_TYPIST_SNAPSHOT', 'FILES_E2E_SOLO_') : [];
        $result = $this->callFiles('POST', $route, $body, 'FILES_E2E_SOLO_SUPERADMIN_TOKEN');
        self::assertSame('tariff_feature_disabled', self::decodeFilesResponse($result, 403)['error_code'] ?? null);
    }

    public static function renderers(): iterable
    {
        yield 'Typst' => ['FILES_E2E_TYPIST_TEMPLATE_ID', 'FILES_E2E_TYPIST_SNAPSHOT'];
        yield 'OOXML and LibreOffice' => ['FILES_E2E_OOXML_TEMPLATE_ID', 'FILES_E2E_OOXML_SNAPSHOT'];
    }

    #[DataProvider('renderers')]
    public function testWorkerRendersAndPersistsAPdfA2bRevision(string $template, string $snapshot): void
    {
        $template = self::uuid(self::setting($template));
        $accepted = self::decodeFilesResponse($this->callFiles('POST', "/api/v1/templates/{$template}/render", $this->renderRequest($snapshot)), 202);
        $job = self::uuid($accepted['render_job_id'] ?? null);
        $deadline = hrtime(true) + 90_000_000_000;

        do {
            $receipt = self::decodeFilesResponse($this->callFiles('GET', "/api/v1/templates/jobs/{$job}"), 200);
            $state = $receipt['status'] ?? null;
            self::assertContains($state, ['queued', 'rendering', 'completed'], 'Render job failed.');
            if ($state === 'completed') {
                break;
            }
            usleep(500_000);
        } while (hrtime(true) < $deadline);

        self::assertSame('completed', $state);
        $reference = $receipt['vaulter_ref'] ?? null;
        self::assertIsString($reference);
        self::assertMatchesRegularExpression('/\Avaulter:[^:]+:[^:]+:[^:]+\z/D', $reference);
        [, $node, $revision] = explode(':', $reference);
        self::uuid($node);
        self::uuid($revision);
        $grant = $this->issueGrant($node);
        $artifact = $this->callFiles('GET', '/api/v1/files/stream/'.rawurlencode($grant));
        self::assertSame(200, $artifact->getStatusCode());
        $pdf = (string) $artifact->getBody();
        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertMatchesRegularExpression('/<pdfaid:part>\s*2\s*<\/pdfaid:part>/', $pdf);
        self::assertMatchesRegularExpression('/<pdfaid:conformance>\s*B\s*<\/pdfaid:conformance>/i', $pdf);
        self::assertSame(hash('sha256', $pdf), $receipt['sha256']);
        self::assertSame(strlen($pdf), $receipt['bytes_size']);
    }

    public function testRecoveryVerifiesANonemptyTrustedInventory(): void
    {
        $this->artisan('files:verify-recovery', [
            '--manifest' => self::setting('FILES_E2E_RECOVERY_MANIFEST'),
            '--root' => self::setting('FILES_E2E_RECOVERY_ROOT'),
        ])->assertSuccessful();
    }

    private function renderRequest(string $snapshot, string $fixturePrefix = 'FILES_E2E_'): array
    {
        $data = json_decode(self::setting($snapshot), flags: JSON_THROW_ON_ERROR);
        self::assertIsObject($data);

        return [
            'idempotency_key' => 'jcs-sha256-v1:'.hash('sha256', (string) Str::uuid7()),
            'output_format' => 'pdf_a2b',
            'target_drive_id' => self::uuid(self::setting($fixturePrefix.'DRIVE_ID')),
            'target_folder_node_id' => self::uuid(self::setting($fixturePrefix.'FOLDER_ID')),
            'snapshot' => $data,
        ];
    }

    private function stageAndAppend(string $bytes, string $name): string
    {
        $created = $this->callFiles('POST', '/api/v1/files/uploads/tus', [
            'drive_id' => self::uuid(self::setting('FILES_E2E_DRIVE_ID')),
            'parent_id' => self::uuid(self::setting('FILES_E2E_FOLDER_ID')),
            'name' => $name,
            'mime_type' => 'text/plain',
            'sha256' => hash('sha256', $bytes),
        ], headers: ['Tus-Resumable' => '1.0.0', 'Upload-Length' => (string) strlen($bytes)]);
        self::assertSame(201, $created->getStatusCode());
        $location = $created->getHeaderLine('Location');
        self::assertMatchesRegularExpression('~\A/api/v1/files/uploads/tus/[0-9a-f-]{36}\z~D', $location);

        $offset = 0;
        foreach (str_split($bytes, 4 * 1024 * 1024) as $chunk) {
            $part = $this->callFiles('PATCH', $location, $chunk, headers: [
                'Tus-Resumable' => '1.0.0',
                'Content-Type' => 'application/offset+octet-stream',
                'Upload-Offset' => (string) $offset,
            ]);
            $offset += strlen($chunk);
            self::assertSame(204, $part->getStatusCode());
            self::assertSame((string) $offset, $part->getHeaderLine('Upload-Offset'));
        }
        $head = $this->callFiles('HEAD', $location);
        self::assertSame(200, $head->getStatusCode());
        self::assertSame((string) strlen($bytes), $head->getHeaderLine('Upload-Offset'));

        return self::uuid(basename($location));
    }

    private function complete(string $upload, string $key): ResponseInterface
    {
        return $this->callFiles('POST', '/api/v1/files/uploads/complete', ['upload_id' => $upload], headers: ['Idempotency-Key' => $key]);
    }

    private function issueGrant(string $node): string
    {
        $grant = self::decodeFilesResponse($this->callFiles('GET', "/api/v1/files/{$node}/stream?ttl=30"), 200)['stream_grant'] ?? null;
        self::assertIsString($grant);
        self::assertNotSame('', $grant);

        return $grant;
    }

    private function callFiles(
        string $method,
        string $route,
        array|string|null $data = null,
        string $token = 'FILES_E2E_PRO_TOKEN',
        array $headers = [],
    ): ResponseInterface {
        $options = ['headers' => $headers + ['Authorization' => 'Bearer '.self::setting($token)]];
        if ($data !== null) {
            $options[is_string($data) ? 'body' : 'json'] = $data;
        }

        return $this->files->request($method, $route, $options);
    }

    private static function decodeFilesResponse(ResponseInterface $response, int $status): array
    {
        self::assertSame($status, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    private static function origin(string $name): string
    {
        $origin = self::setting($name);
        $parts = parse_url($origin);
        self::assertIsArray($parts);
        self::assertArrayHasKey('host', $parts);
        self::assertArrayNotHasKey('user', $parts);
        self::assertArrayNotHasKey('query', $parts);
        self::assertContains($parts['scheme'] ?? null, ['http', 'https']);
        if ($parts['scheme'] === 'http') {
            self::assertContains($parts['host'], ['127.0.0.1', 'localhost', '[::1]']);
        }

        return rtrim($origin, '/').'/';
    }

    private static function setting(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value) || $value === '') {
            throw new RuntimeException("Phase 05 qualification requires {$name}.");
        }

        return $value;
    }

    private static function uuid(mixed $value): string
    {
        self::assertIsString($value);
        self::assertTrue(Str::isUuid($value));

        return $value;
    }
}

final readonly class FilesRealtimeCloseProbe
{
    private Process $process;

    public function __construct(array $docs, array $sheets, string $root)
    {
        $client = <<<'JS'
            import { createRequire } from 'node:module';
            import { randomUUID } from 'node:crypto';
            import { readFileSync } from 'node:fs';
            const require = createRequire(process.argv[1]);
            const { HocuspocusProvider } = require('@hocuspocus/provider');
            const { docs, sheets } = JSON.parse(readFileSync(0, 'utf8'));
            const room = new URL(docs.url);
            room.searchParams.set('client_session_id', randomUUID());
            const provider = new HocuspocusProvider({ url: room.href, name: docs.room, token: docs.token });
            const socket = new WebSocket(sheets.endpoint, 'univer-sheets.v1');
            const admitted = new Set();
            const closed = new Set();
            function ready(name) {
                admitted.add(name);
                if (admitted.size === 2) process.stdout.write('admitted\n');
            }
            function onClose(name, code) {
                if (!admitted.has(name) || code !== 4403) process.exit(2);
                closed.add(name);
                if (closed.size === 2) process.stdout.write('closed\n', () => process.exit(0));
            }
            provider.on('synced', ({ state }) => { if (state) ready('docs'); });
            provider.on('authenticationFailed', () => process.exit(3));
            provider.on('close', ({ event }) => onClose('docs', event.code));
            socket.addEventListener('open', () => socket.send(JSON.stringify({ type: 'open', token: sheets.token })));
            socket.addEventListener('message', ({ data }) => { if (JSON.parse(data).type === 'state') ready('sheets'); });
            socket.addEventListener('close', event => onClose('sheets', event.code));
            socket.addEventListener('error', () => process.exit(4));
            setTimeout(() => process.exit(5), 20000);
            JS;
        $package = $root.'/.private-vendor/vaulter-collaboration/packages/hub/package.json';
        $this->process = new Process(['node', '--input-type=module', '-e', $client, $package],
            $root, input: json_encode(['docs' => $docs, 'sheets' => $sheets], JSON_THROW_ON_ERROR), timeout: 22);
    }

    public function awaitAdmission(): bool
    {
        $this->process->start();

        return $this->process->waitUntil(static fn (string $stream, string $line): bool => $stream === Process::OUT
            && str_contains($line, "admitted\n"));
    }

    public function closedWithinFiveSeconds(): bool
    {
        $deadline = hrtime(true) + 5_000_000_000;
        while ($this->process->isRunning() && hrtime(true) < $deadline) {
            usleep(20_000);
        }

        return $this->process->isSuccessful() && str_contains($this->process->getOutput(), "closed\n");
    }

    public function stop(): void
    {
        $this->process->stop(0);
    }
}

final readonly class FilesDocxRoundTripProbe
{
    public function __construct(private Client $client, private string $token) {}

    public function verify(string $node, string $expectedText): void
    {
        $base = "/api/v1/docs/{$node}/docx";
        $export = $this->client->post($base.'/export', ['headers' => $this->headers()]);
        $file = $this->artifact($base, $export, 'completed');
        Assert::assertStringStartsWith("PK\x03\x04", (string) $file->getBody());
        Assert::assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $file->getHeaderLine('Content-Type'));

        $import = $this->client->post($base.'/import', [
            'headers' => $this->headers(),
            'multipart' => [['name' => 'file', 'filename' => 'round-trip.docx', 'contents' => (string) $file->getBody()]],
        ]);
        $preview = $this->artifact($base, $import, 'preview_ready');
        $doc = json_decode((string) $preview->getBody(), true, flags: JSON_THROW_ON_ERROR);
        Assert::assertSame('doc', $doc['type'] ?? null);
        Assert::assertStringContainsString($expectedText, json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function artifact(string $base, ResponseInterface $accepted, string $terminal): ResponseInterface
    {
        Assert::assertSame(202, $accepted->getStatusCode());
        $queued = json_decode((string) $accepted->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $job = $queued['data']['id'] ?? null;
        Assert::assertIsString($job);
        Assert::assertTrue(Str::isUuid($job));
        $uri = $base.'/jobs/'.$job;
        $options = ['headers' => ['Authorization' => 'Bearer '.$this->token]];
        $deadline = hrtime(true) + 75_000_000_000;
        do {
            $response = $this->client->get($uri, $options);
            Assert::assertSame(200, $response->getStatusCode());
            $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $state = $body['data']['state'] ?? null;
            Assert::assertContains($state, ['queued', 'running', $terminal]);
            if ($state === $terminal) {
                $output = $this->client->get($uri.'/artifact', $options);
                Assert::assertSame(200, $output->getStatusCode());

                return $output;
            }
            usleep(500_000);
        } while (hrtime(true) < $deadline);

        Assert::fail('DOCX worker did not publish the artifact before the deadline.');
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.$this->token, 'Idempotency-Key' => 'p57-docx:'.Str::uuid7()];
    }
}
