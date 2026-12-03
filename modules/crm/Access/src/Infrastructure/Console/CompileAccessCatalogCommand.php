<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Console;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Access\Application\Services\PermissionCatalogCompilationPass;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\ModuleManifest;
use Illuminate\Console\Command;
use ReflectionClass;
use RuntimeException;

/**
 * AOT permission catalog compiler command (`artisan access:catalog:compile`).
 * Compiles all Ring-1 `PermissionCatalogContributor`s into OPcache PHP + canonical JSON (`ADR-N17`, `S13`).
 */
final class CompileAccessCatalogCommand extends Command
{
    protected $signature = 'access:catalog:compile
        {--strict : Fail on any contributor discovery or ownership error}
        {--php-out= : Override output path for compiled OPcache PHP catalog}
        {--json-out= : Override output path for architecture/manifests/access-catalog.json}';

    protected $description = 'Compile pluggable PermissionCatalogContributor definitions into bootstrap/cache/access_catalog.php and architecture/manifests/access-catalog.json.';

    public function handle(PermissionCatalogCompilationPass $compiler): int
    {
        $repoRoot = dirname(__DIR__, 5);
        $phpOut = is_string($this->option('php-out')) && $this->option('php-out') !== ''
            ? $this->option('php-out')
            : $repoRoot.'/apps/crm/bootstrap/cache/access_catalog.php';
        $jsonOut = is_string($this->option('json-out')) && $this->option('json-out') !== ''
            ? $this->option('json-out')
            : $repoRoot.'/architecture/manifests/access-catalog.json';

        [$contributors, $ownershipMap] = self::discoverFromWorkspace($repoRoot);
        $catalog = $compiler->compile($contributors, $ownershipMap);

        self::writeCatalogArtifacts($catalog, $phpOut, $jsonOut);

        $this->info(sprintf(
            'Compiled access catalog: %d permissions, %d presets, sha256=%s',
            count($catalog->permissions),
            count($catalog->presets),
            $catalog->catalogSha256,
        ));

        return self::SUCCESS;
    }

    /**
     * @return array{0: list<PermissionCatalogContributor>, 1: array<string, mixed>}
     */
    public static function discoverFromWorkspace(string $repoRoot): array
    {
        $root = rtrim($repoRoot, '/');
        $modulesJsonPath = $root.'/architecture/manifests/modules.json';
        if (!is_file($modulesJsonPath)) {
            throw new RuntimeException(sprintf('modules.json not found at "%s".', $modulesJsonPath));
        }

        $decoded = json_decode((string) file_get_contents($modulesJsonPath), true, flags: JSON_THROW_ON_ERROR);
        $ownershipMap = [];
        foreach ($decoded['modules'] ?? [] as $mod) {
            if (!is_array($mod) || !is_string($mod['id'] ?? null)) {
                continue;
            }
            $id = $mod['id'];
            $schemas = is_array($mod['owns_schemas'] ?? null) ? array_values(array_map(strval(...), $mod['owns_schemas'])) : [];
            $domains = $schemas;
            if ($id === 'Organization') {
                $domains[] = 'org';
            } elseif ($id === 'Access') {
                $domains[] = 'wire';
                $domains[] = 'webhooks';
            } elseif ($id === 'EntityDirectory') {
                $domains[] = 'wire';
            }
            $ownershipMap[$id] = [
                'module' => $id,
                'cell' => (string) ($mod['cell'] ?? ''),
                'kind' => (string) ($mod['kind'] ?? 'core'),
                'domains' => array_values(array_unique($domains)),
            ];
        }

        $manifestPatterns = [
            $root.'/modules/*/*/src/*Manifest.php',
            $root.'/modules/*/*/src/Infrastructure/*Manifest.php',
        ];

        $manifestFiles = [];
        foreach ($manifestPatterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                $manifestFiles[] = $file;
            }
        }
        $manifestFiles = array_values(array_unique($manifestFiles));
        sort($manifestFiles, SORT_STRING);

        $contributors = [];
        $seenClasses = [];

        foreach ($manifestFiles as $file) {
            $fqcn = self::extractDeclaredClass($file);
            if ($fqcn === null) {
                continue;
            }
            if (!class_exists($fqcn)) {
                require_once $file;
            }
            if (!class_exists($fqcn)) {
                continue;
            }

            $ref = new ReflectionClass($fqcn);
            if ($ref->isAbstract() || $ref->isInterface() || !$ref->implementsInterface(ModuleManifest::class)) {
                continue;
            }

            $ctor = $ref->getConstructor();
            if ($ctor !== null && $ctor->getNumberOfRequiredParameters() > 0) {
                continue;
            }

            /** @var ModuleManifest $manifest */
            $manifest = $ref->newInstance();
            $moduleName = self::moduleNameFromFqcn($fqcn);

            if (!isset($ownershipMap[$moduleName])) {
                $domains = $manifest->ownedSchemas();
                if ($moduleName === 'EntityDirectory') {
                    $domains[] = 'wire';
                }
                $ownershipMap[$moduleName] = [
                    'module' => $moduleName,
                    'cell' => $manifest->cellId(),
                    'kind' => str_contains($fqcn, '\\Verticals\\') ? 'vertical' : 'core',
                    'domains' => array_values(array_unique($domains)),
                ];
            }

            foreach ($manifest->permissionCatalogContributors() as $contributorClass) {
                if (isset($seenClasses[$contributorClass])) {
                    continue;
                }
                $seenClasses[$contributorClass] = true;

                if ($contributorClass === $fqcn && $manifest instanceof PermissionCatalogContributor) {
                    $contributors[] = $manifest;
                    continue;
                }

                $cRef = new ReflectionClass($contributorClass);
                $cCtor = $cRef->getConstructor();
                if ($cCtor !== null && $cCtor->getNumberOfRequiredParameters() > 0) {
                    continue;
                }
                $instance = $cRef->newInstance();
                if ($instance instanceof PermissionCatalogContributor) {
                    $contributors[] = $instance;
                }
            }
        }

        return [$contributors, $ownershipMap];
    }

    public static function writeCatalogArtifacts(
        CompiledPermissionCatalog $catalog,
        string $phpCachePath,
        string $jsonManifestPath,
    ): void {
        $payload = $catalog->toArray();
        $phpContent = "<?php\n\ndeclare(strict_types=1);\n\nreturn ".var_export($payload, true).";\n";

        $canonicalizer = new JcsCanonicalizer();
        $canonicalJson = $canonicalizer->canonicalizeValue($payload, zeroFloat: true);
        $decodedCanonical = json_decode($canonicalJson, true, flags: JSON_THROW_ON_ERROR);
        $jsonContent = json_encode(
            $decodedCanonical,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        )."\n";

        self::atomicWrite($phpCachePath, $phpContent);
        self::atomicWrite($jsonManifestPath, $jsonContent);
    }

    private static function atomicWrite(string $path, string $content): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('Unable to create directory "%s".', $dir));
        }

        $tmp = $dir.'/.'.basename($path).'.tmp.'.bin2hex(random_bytes(6));
        if (file_put_contents($tmp, $content) === false) {
            @unlink($tmp);
            throw new RuntimeException(sprintf('Unable to write temporary file "%s".', $tmp));
        }
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException(sprintf('Unable to atomically rename "%s" to "%s".', $tmp, $path));
        }
    }

    private static function moduleNameFromFqcn(string $fqcn): string
    {
        $parts = explode('\\', ltrim($fqcn, '\\'));
        if (count($parts) >= 3 && $parts[0] === 'FlexCrm' && in_array($parts[1], ['Modules', 'Verticals'], true)) {
            return $parts[2];
        }

        return $fqcn;
    }

    private static function extractDeclaredClass(string $filePath): ?string
    {
        $source = file_get_contents($filePath);
        if (!is_string($source)) {
            return null;
        }

        $tokens = token_get_all($source);
        $count = count($tokens);
        $namespace = '';

        for ($i = 0; $i < $count; ++$i) {
            $tok = $tokens[$i];
            if (!is_array($tok)) {
                continue;
            }
            if ($tok[0] === T_NAMESPACE) {
                $ns = '';
                for (++$i; $i < $count; ++$i) {
                    $t = $tokens[$i];
                    if ($t === ';' || $t === '{') {
                        break;
                    }
                    if (is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NS_SEPARATOR], true)) {
                        $ns .= $t[1];
                    }
                }
                $namespace = trim($ns, '\\');
                continue;
            }
            if ($tok[0] === T_CLASS) {
                $prev = $i - 1;
                while ($prev >= 0 && is_array($tokens[$prev]) && $tokens[$prev][0] === T_WHITESPACE) {
                    --$prev;
                }
                if ($prev >= 0 && is_array($tokens[$prev]) && $tokens[$prev][0] === T_DOUBLE_COLON) {
                    continue;
                }
                for (++$i; $i < $count; ++$i) {
                    $t = $tokens[$i];
                    if (is_array($t) && $t[0] === T_STRING) {
                        return $namespace !== '' ? $namespace.'\\'.$t[1] : $t[1];
                    }
                }
            }
        }

        return null;
    }
}
