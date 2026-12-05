<?php

declare(strict_types=1);

namespace Tests\Docker;

use PHPUnit\Framework\TestCase;

/**
 * Root compose.prod.yaml composes chassis plus the module fragments under modules/<cell>/deploy/.
 */
final class ComposeModuleCompositionTest extends TestCase
{
    private string $repoRoot;
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = dirname(__DIR__, 3);
        $this->tmpDir = sys_get_temp_dir().'/flexcrm-compose-modules-'.bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tmpDir)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $path = $file->getPathname();
            if ($file->isDir() && !$file->isLink()) {
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($this->tmpDir);
        parent::tearDown();
    }

    public function testDefaultRootEntryResolvesChassisAndEveryModule(): void
    {
        $config = $this->dockerComposeConfig($this->repoRoot.'/compose.prod.yaml', rewriteIncludes: false);
        $projection = $this->projection($config);

        self::assertSame(['net-data', 'net-edge', 'net-egress', 'net-mesh'], $projection['networks']);
        self::assertContains('feed-storage', $projection['volumes']);
        self::assertContains('postgres-data', $projection['volumes']);
        self::assertArrayHasKey('edge-proxy', $projection['services']);
        self::assertArrayHasKey('feed-http', $projection['services']);
        self::assertArrayHasKey('proxyma', $projection['services']);

        $publishers = [];
        foreach ($projection['services'] as $name => $service) {
            self::assertTrue($service['read_only'], $name);
            self::assertContains('ALL', $service['cap_drop'], $name);
            self::assertContains('no-new-privileges:true', $service['security_opt'], $name);
            if ($service['ports'] !== []) {
                $publishers[] = $name;
            }
        }
        self::assertSame(['edge-proxy'], $publishers);
        self::assertSame([['80', 8080], ['443', 8443]], $projection['services']['edge-proxy']['ports']);
    }

    public function testOmittingFeedDropsOnlyFeedServices(): void
    {
        $full = $this->projection($this->dockerComposeConfig($this->repoRoot.'/compose.prod.yaml', rewriteIncludes: false));
        $raw = (string) file_get_contents($this->repoRoot.'/compose.prod.yaml');
        $withoutFeed = preg_replace(
            '/^  - path: modules\/feed\/deploy\/compose\.yaml\n    project_directory: \.\n/m',
            '',
            $raw,
            1,
            $replacements,
        );
        self::assertSame(1, $replacements);
        $path = $this->tmpDir.'/without-feed.yaml';
        file_put_contents($path, $withoutFeed);

        $omitted = $this->projection($this->dockerComposeConfig($path, rewriteIncludes: true));
        self::assertSame(['feed-http', 'feed-scheduler', 'feed-worker'], array_values(array_diff(array_keys($full['services']), array_keys($omitted['services']))));
        self::assertSame([], array_values(array_diff(array_keys($omitted['services']), array_keys($full['services']))));
        self::assertSame(['feed-storage'], array_values(array_diff($full['volumes'], $omitted['volumes'])));
        self::assertSame($full['networks'], $omitted['networks']);
        foreach ($omitted['services'] as $name => $service) {
            self::assertSame($full['services'][$name], $service, $name);
        }

        $check = $this->runCommand([PHP_BINARY, $this->repoRoot.'/tools/bin/compose-prod', '--check', '--file='.$path]);
        self::assertSame(0, $check['code'], $check['stderr'].$check['stdout']);
    }

    public function testDisablingReadOnlyOnACopyFailsClosed(): void
    {
        $raw = (string) file_get_contents($this->repoRoot.'/compose.prod.yaml');
        $mutated = preg_replace('/\bread_only:\s*true\b/', 'read_only: false', $raw, 1, $replacements);
        self::assertSame(1, $replacements);
        $path = $this->tmpDir.'/read-only-off.yaml';
        file_put_contents($path, $mutated);

        $check = $this->runCommand([PHP_BINARY, $this->repoRoot.'/tools/bin/compose-prod', '--check', '--file='.$path]);
        self::assertNotSame(0, $check['code'], $check['stdout']);
        self::assertStringContainsString('read_only', $check['stderr']);
    }

    /** @return array<string, mixed> */
    private function dockerComposeConfig(string $composeFile, bool $rewriteIncludes): array
    {
        if ($rewriteIncludes) {
            $result = $this->runCommand([
                PHP_BINARY,
                $this->repoRoot.'/tools/bin/compose-prod',
                '--file='.$composeFile,
                'config',
                '--format',
                'json',
            ]);
        } else {
            $result = $this->runCommand([
                'docker', 'compose', '-f', $composeFile, 'config', '--format', 'json',
            ]);
        }
        self::assertSame(0, $result['code'], $result['stderr']);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * @param array<string, mixed> $config
     * @return array{services: array<string, array{read_only: mixed, cap_drop: mixed, security_opt: mixed, networks: list<string>, ports: list<array{0: mixed, 1: mixed}>, image: mixed, user: mixed}>, networks: list<string>, volumes: list<string>}
     */
    private function projection(array $config): array
    {
        $services = [];
        foreach ($config['services'] ?? [] as $name => $service) {
            if (!is_array($service)) {
                continue;
            }
            $ports = [];
            foreach ($service['ports'] ?? [] as $port) {
                if (!is_array($port)) {
                    continue;
                }
                $ports[] = [$port['published'] ?? null, $port['target'] ?? null];
            }
            $networks = array_keys(is_array($service['networks'] ?? null) ? $service['networks'] : []);
            sort($networks);
            $services[(string) $name] = [
                'read_only' => $service['read_only'] ?? null,
                'cap_drop' => $service['cap_drop'] ?? null,
                'security_opt' => $service['security_opt'] ?? null,
                'networks' => $networks,
                'ports' => $ports,
                'image' => $service['image'] ?? null,
                'user' => $service['user'] ?? null,
            ];
        }
        ksort($services);
        $networks = array_keys(is_array($config['networks'] ?? null) ? $config['networks'] : []);
        sort($networks);
        $volumes = array_keys(is_array($config['volumes'] ?? null) ? $config['volumes'] : []);
        sort($volumes);

        return ['services' => $services, 'networks' => $networks, 'volumes' => $volumes];
    }

    /**
     * @param list<string> $command
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runCommand(array $command): array
    {
        $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repoRoot);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($proc), 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
