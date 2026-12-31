<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class SitesFlexCmsIsolationDeptracTest extends TestCase
{
    public function testGeneratedModulesCrmConfigForbidsSitesToFlexCmsCmsVertical(): void
    {
        $root = dirname(__DIR__, 3);
        $configPath = $root.'/tools/deptrac/modules-crm.yaml';
        self::assertFileExists($configPath);

        $yaml = (string) file_get_contents($configPath);
        self::assertStringContainsString('name: FlexCmsCmsVertical', $yaml);
        self::assertStringContainsString('FlexCmsCmsVertical: []', $yaml);
        self::assertMatchesRegularExpression('/^\s+Sites_Contracts:\s*\[([^\]]+)\]/m', $yaml);
        self::assertMatchesRegularExpression('/^\s+Sites_Internal:\s*\[([^\]]+)\]/m', $yaml);

        preg_match('/^\s+Sites_Contracts:\s*\[([^\]]+)\]/m', $yaml, $mContracts);
        preg_match('/^\s+Sites_Internal:\s*\[([^\]]+)\]/m', $yaml, $mInternal);
        self::assertStringNotContainsString('FlexCmsCmsVertical', $mContracts[1] ?? '');
        self::assertStringNotContainsString('FlexCmsCmsVertical', $mInternal[1] ?? '');
    }

    public function testDeptracRejectsFlexCmsSiteImportInsideSitesModule(): void
    {
        $root = dirname(__DIR__, 3);
        $deptracBin = $root.'/tools/vendor/deptrac/deptrac/bin/deptrac';
        self::assertFileExists($deptracBin);

        $tmpDir = sys_get_temp_dir().'/flexcrm-sites-deptrac-'.bin2hex(random_bytes(6));
        mkdir($tmpDir.'/src/Application', 0775, true);

        $probeFile = $tmpDir.'/src/Application/TempLeakProbe.php';
        file_put_contents($probeFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application;

use FlexCMS\Site\SiteResolver;

final readonly class TempLeakProbe
{
    public function __construct(public ?SiteResolver $resolver = null) {}
}
PHP);

        $baseYaml = (string) file_get_contents($root.'/tools/deptrac/modules-crm.yaml');
        $probeYaml = (string) preg_replace(
            '/  paths:\n(?:\s+- [^\n]+\n)+/',
            "  paths:\n    - {$tmpDir}/src\n",
            $baseYaml,
            1,
        );
        $probeConfig = $tmpDir.'/deptrac.yaml';
        file_put_contents($probeConfig, $probeYaml);

        $stdoutFile = $tmpDir.'/stdout.json';
        $stderrFile = $tmpDir.'/stderr.log';

        try {
            $cmd = [PHP_BINARY, '-d', 'opcache.enable_cli=0', $deptracBin, 'analyse', '--config-file='.$probeConfig, '--no-cache', '--no-progress', '--formatter=json'];
            $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']], $pipes, $root);
            self::assertIsResource($proc);
            $exitCode = proc_close($proc);

            $stdout = is_file($stdoutFile) ? (string) file_get_contents($stdoutFile) : '';
            $stderr = is_file($stderrFile) ? (string) file_get_contents($stderrFile) : '';

            $decoded = json_decode($stdout, true);
            $violations = is_array($decoded) ? ($decoded['Report']['Violations'] ?? 0) : 0;

            self::assertNotSame(0, $exitCode, "Expected Deptrac to reject FlexCMS\\Site import in Sites. stderr={$stderr}");
            self::assertGreaterThan(0, $violations, "Expected >0 Deptrac violations for Sites -> FlexCMS\\Site leak. stdout={$stdout}");
        } finally {
            @unlink($stdoutFile);
            @unlink($stderrFile);
            @unlink($probeConfig);
            @unlink($probeFile);
            @rmdir($tmpDir.'/src/Application');
            @rmdir($tmpDir.'/src');
            @rmdir($tmpDir);
        }
    }
}
