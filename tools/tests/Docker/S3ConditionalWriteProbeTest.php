<?php

declare(strict_types=1);

namespace Tests\Docker;

use PHPUnit\Framework\TestCase;

/**
 * 8-racer S3 Conditional PutObject (If-None-Match: "*") CAS probe & SeaweedFS config checks (I-7, S12, FM-24).
 */
final class S3ConditionalWriteProbeTest extends TestCase
{
    private string $repoRoot;
    private string $tmpDir;
    private ?array $compose = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = dirname(__DIR__, 3);
        $this->tmpDir = sys_get_temp_dir() . '/flexcrm-s3-probe-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        if ($this->compose !== null) {
            $this->runCompose('down', '--volumes');
        }
        $this->rmRf($this->tmpDir);
        parent::tearDown();
    }

    public function testEightConcurrentPhpWorkersRaceIfNoneMatchStarConditionalPut(): void
    {
        $endpoint = rtrim(getenv('SEAWEEDFS_S3_ENDPOINT') ?: $this->startSeaweedFs(), '/');
        $accessKey = getenv('SEAWEEDFS_ACCESS_KEY') ?: 'flexcrm-dev-access';
        $secretKey = getenv('SEAWEEDFS_SECRET_KEY') ?: 'flexcrm-dev-secret-key';
        $bucket = getenv('SEAWEEDFS_BUCKET') ?: 'flexcrm-cas-probe';

        $workerScript = $this->writeRacerScript();
        require $workerScript;
        $result = \flexcrmCasSignedRequest('PUT', $endpoint, "/{$bucket}", '', [], $accessKey, $secretKey);
        self::assertContains($result['status'], [200, 409], 'Live SeaweedFS bucket creation failed: ' . json_encode($result));

        $objectKey = 'cas-probe-' . bin2hex(random_bytes(8)) . '.bin';
        $uri = "/{$bucket}/{$objectKey}";
        $processes = [];
        $outputs = [];
        try {
            for ($i = 0; $i < 8; $i++) {
                $workerEnv = array_merge(getenv(), [
                    'SEAWEEDFS_ACCESS_KEY' => $accessKey,
                    'SEAWEEDFS_SECRET_KEY' => $secretKey,
                ]);
                $cmd = [PHP_BINARY, $workerScript, $endpoint, $uri, (string) $i];
                $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, env_vars: $workerEnv);
                self::assertIsResource($proc, "Failed to spawn S3 racer worker #{$i}");
                stream_set_timeout($pipes[1], 10);
                $processes[$i] = [$proc, $pipes];
            }

            // Wait until all workers have reached the same barrier before any PUT.
            foreach ($processes as [, $pipes]) {
                self::assertSame("ready\n", fgets($pipes[1]));
            }
            foreach ($processes as [, $pipes]) {
                self::assertSame(3, fwrite($pipes[0], "go\n"));
                fclose($pipes[0]);
            }
            foreach ($processes as $i => [$proc, $pipes]) {
                $stdout = fgets($pipes[1]);
                self::assertIsString($stdout, "No response from SeaweedFS racer #{$i}");
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exit = proc_close($proc);
                unset($processes[$i]);
                self::assertSame(0, $exit, "SeaweedFS racer #{$i} failed: {$stderr}");
                $outputs[$i] = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            }

            $counts = array_count_values(array_column($outputs, 'status'));
            self::assertSame(1, $counts[200] ?? 0, 'Expected exactly one HTTP 200: ' . json_encode($outputs));
            self::assertSame(7, $counts[412] ?? 0, 'Expected exactly seven HTTP 412: ' . json_encode($outputs));

            $winner = array_search(200, array_column($outputs, 'status'), true);
            $stored = \flexcrmCasSignedRequest('GET', $endpoint, $uri, '', [], $accessKey, $secretKey);
            self::assertSame(200, $stored['status']);
            self::assertSame("cas-racer-{$winner}-" . str_repeat('x', 256), $stored['body']);
        } finally {
            foreach ($processes as [$proc, $pipes]) {
                proc_terminate($proc);
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                proc_close($proc);
            }
            \flexcrmCasSignedRequest('DELETE', $endpoint, $uri, '', [], $accessKey, $secretKey);
        }
    }

    public function testSeaweedFsConfigAndGcRetentionInequality(): void
    {
        $s3JsonPath = $this->repoRoot . '/docker/seaweedfs/s3.json';
        self::assertFileExists($s3JsonPath);

        $s3Config = json_decode((string) file_get_contents($s3JsonPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($s3Config);
        self::assertNotEmpty($s3Config['identities'] ?? []);

        $firstIdentity = $s3Config['identities'][0];
        self::assertNotEmpty($firstIdentity['credentials'][0]['accessKey'] ?? '');
        self::assertNotEmpty($firstIdentity['credentials'][0]['secretKey'] ?? '');
        self::assertContains('Write', $firstIdentity['actions'] ?? []);
        self::assertContains('Read', $firstIdentity['actions'] ?? []);

        $composeDev = (string) file_get_contents($this->repoRoot . '/compose.yaml');
        self::assertStringContainsString('seaweedfs', $composeDev);
        self::assertStringContainsString('/etc/seaweedfs/s3.json', $composeDev);

        // S12 / ADR-008: GC_retention_hours > PITR_window_hours + 48h (168h + 48h = 216h -> min whole hour 217h)
        $pitrWindowHours = 168;
        self::assertFalse(self::isValidGcRetentionHours(216, $pitrWindowHours));
        self::assertTrue(self::isValidGcRetentionHours(217, $pitrWindowHours));

        $composeProd = (string) file_get_contents($this->repoRoot . '/compose.prod.yaml');
        $rootDir = dirname($this->repoRoot . '/compose.prod.yaml');
        if (preg_match_all('/^[ \t]*-[ \t]*path:[ \t]*(\S+)[ \t]*$/m', $composeProd, $includes) > 0) {
            foreach ($includes[1] as $relativePath) {
                $fragment = str_starts_with($relativePath, '/') ? $relativePath : $rootDir . '/' . $relativePath;
                $composeProd .= "\n" . (string) file_get_contents($fragment);
            }
        }
        self::assertMatchesRegularExpression('/S3_GC_RETENTION_HOURS:\s*\$\{S3_GC_RETENTION_HOURS:-217\}/', $composeProd);
    }

    private static function isValidGcRetentionHours(int $gcRetentionHours, int $pitrWindowHours): bool
    {
        return $gcRetentionHours > ($pitrWindowHours + 48);
    }

    private function startSeaweedFs(): string
    {
        $project = 'p16-s3-' . bin2hex(random_bytes(6));
        $this->compose = ['docker', 'compose', '-p', $project, '-f', $this->repoRoot . '/compose.yaml'];

        [$exit, $output] = $this->runCompose('up', '-d', '--wait', '--wait-timeout=90', 'seaweedfs');
        self::assertSame(0, $exit, $output);
        [$exit, $output] = $this->runCompose('port', 'seaweedfs', '8333');
        self::assertSame(0, $exit, $output);
        $endpoint = trim($output);
        self::assertMatchesRegularExpression('/^127\.0\.0\.1:[1-9][0-9]*$/D', $endpoint);
        return 'http://' . $endpoint;
    }

    private function runCompose(string ...$args): array
    {
        $log = $this->tmpDir . '/compose.log';
        $proc = proc_open(
            [...$this->compose, ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->repoRoot,
            array_merge(getenv(), ['SEAWEEDFS_S3_PORT' => '0', 'SEAWEEDFS_FILER_PORT' => '0']),
        );
        self::assertIsResource($proc);
        return [proc_close($proc), file_get_contents($log)];
    }

    private function writeRacerScript(): string
    {
        $path = $this->tmpDir . '/racer.php';
        $code = <<<'PHP'
<?php
declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    [$endpoint, $uri, $workerIdx] = array_slice($argv, 1);
    echo "ready\n";
    if (fgets(STDIN) !== "go\n") {
        exit(1);
    }

    $payload = "cas-racer-{$workerIdx}-" . str_repeat('x', 256);
    $res = flexcrmCasSignedRequest(
        'PUT',
        $endpoint,
        $uri,
        $payload,
        ['If-None-Match' => '*'],
        getenv('SEAWEEDFS_ACCESS_KEY'),
        getenv('SEAWEEDFS_SECRET_KEY'),
    );
    echo json_encode($res, JSON_THROW_ON_ERROR) . "\n";
}

function flexcrmCasSignedRequest(
    string $method,
    string $endpoint,
    string $uri,
    string $body,
    array $extraHeaders,
    string $accessKey,
    string $secretKey,
): array {
    $parsed = parse_url($endpoint);
    $hostHeader = $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
    $amzDate = gmdate('Ymd\THis\Z');
    $dateStamp = substr($amzDate, 0, 8);
    $region = 'us-east-1';
    $service = 's3';
    $payloadHash = hash('sha256', $body);

    $headers = [
        'host' => $hostHeader,
        'x-amz-content-sha256' => $payloadHash,
        'x-amz-date' => $amzDate,
    ];
    foreach ($extraHeaders as $k => $v) {
        $headers[strtolower($k)] = $v;
    }
    ksort($headers, SORT_STRING);

    $canonicalHeaders = '';
    foreach ($headers as $k => $v) {
        $canonicalHeaders .= $k . ':' . trim($v) . "\n";
    }
    $signedHeaders = implode(';', array_keys($headers));
    $canonicalRequest = implode("\n", [$method, $uri, '', $canonicalHeaders, $signedHeaders, $payloadHash]);
    $credentialScope = "{$dateStamp}/{$region}/{$service}/aws4_request";
    $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $credentialScope, hash('sha256', $canonicalRequest)]);

    $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
    $kRegion = hash_hmac('sha256', $region, $kDate, true);
    $kService = hash_hmac('sha256', $service, $kRegion, true);
    $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
    $signature = hash_hmac('sha256', $stringToSign, $kSigning);

    $auth = "AWS4-HMAC-SHA256 Credential={$accessKey}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";
    $rawHeaders = [
        "Host: {$hostHeader}",
        "x-amz-content-sha256: {$payloadHash}",
        "x-amz-date: {$amzDate}",
        "Authorization: {$auth}",
        'Content-Length: ' . strlen($body),
        'Connection: close',
    ];
    foreach ($extraHeaders as $k => $v) {
        $rawHeaders[] = "{$k}: {$v}";
    }

    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $rawHeaders),
            'content' => $body,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 10,
        ],
    ]);
    $respBody = @file_get_contents($endpoint . $uri, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/\s([0-9]{3})\s/', $http_response_header[0], $m) === 1) {
        $status = (int) $m[1];
    }
    return ['status' => $status, 'body' => $respBody === false ? '' : $respBody];
}
PHP;
        file_put_contents($path, $code);
        return $path;
    }

    private function rmRf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $p = $item->getPathname();
            if ($item->isLink() || !$item->isDir()) {
                @unlink($p);
            } else {
                @rmdir($p);
            }
        }
        @rmdir($dir);
    }
}
