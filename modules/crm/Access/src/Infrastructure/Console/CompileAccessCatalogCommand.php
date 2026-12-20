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
        $repoRoot = dirname(__DIR__, 6);
        $phpOut = is_string($this->option('php-out')) && $this->option('php-out') !== ''
            ? $this->option('php-out')
            : $repoRoot.'/apps/crm/bootstrap/cache/access_catalog.php';
        $jsonOut = is_string($this->option('json-out')) && $this->option('json-out') !== ''
            ? $this->option('json-out')
            : $repoRoot.'/architecture/manifests/access-catalog.json';

        $strict = (bool) $this->option('strict');
        [$contributors, $ownershipMap] = self::discoverFromWorkspace($repoRoot, $strict);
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
    public static function discoverFromWorkspace(string $repoRoot, bool $strict = false): array
    {
        $root = rtrim($repoRoot, '/');
        $modulesJsonPath = $root.'/architecture/manifests/modules.json';
        if (!is_file($modulesJsonPath)) {
            throw new RuntimeException(sprintf('modules.json not found at "%s".', $modulesJsonPath));
        }

        $decoded = json_decode((string) file_get_contents($modulesJsonPath), true, flags: JSON_THROW_ON_ERROR);
        $ownershipMap = [];
        $manifestFiles = [];
        foreach ($decoded['modules'] ?? [] as $mod) {
            if (!is_array($mod) || !is_string($mod['id'] ?? null)) {
                continue;
            }
            $id = $mod['id'];
            if (($mod['kind'] ?? '') !== 'vertical' && isset($mod['path'])) {
                $moduleFile = $root.'/'.$mod['path'].'/src/'.$id.'Module.php';
                if (is_file($moduleFile)) {
                    $manifestFiles[] = $moduleFile;
                }
            }
            $schemas = is_array($mod['owns_schemas'] ?? null) ? array_values(array_map(strval(...), $mod['owns_schemas'])) : [];
            $domains = $schemas;
            $legacyDomains = [];
            // Pre-rename permission domains use their module's registered table prefix.
            foreach ($mod['owns_prefixes'] ?? [] as $prefix) {
                if (preg_match('/\A([a-z][a-z0-9]*)_\z/', $prefix, $match) === 1) {
                    $legacyDomains[] = $match[1];
                }
            }
            // Vertical permission domains follow their registered app slot.
            if (($mod['kind'] ?? '') === 'vertical'
                && preg_match('/\Aapp:([a-z][a-z0-9_]*)\z/', (string) ($mod['tariff_slot'] ?? ''), $slot) === 1
                && in_array('vert_'.$slot[1], $schemas, true)) {
                $domains[] = $slot[1];
            }
            if ($id === 'VerticalHost') {
                $domains[] = 'vertical_host';
            } elseif ($id === 'Organization') {
                $domains[] = 'org';
            } elseif ($id === 'Access') {
                $domains[] = 'wire';
                $domains[] = 'webhooks';
            }
            $ownershipMap[$id] = [
                'module' => $id,
                'cell' => (string) ($mod['cell'] ?? ''),
                'kind' => (string) ($mod['kind'] ?? 'core'),
                'domains' => array_values(array_unique($domains)),
                'legacy_domains' => $legacyDomains,
            ];
        }

        $manifestPatterns = [
            $root.'/modules/*/*/src/*Manifest.php',
            $root.'/modules/*/*/src/Infrastructure/*Manifest.php',
        ];

        foreach ($manifestPatterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                $manifestFiles[] = $file;
            }
        }
        $calendarManifest = $root.'/modules/crm/Calendar/src/Presentation/Manifest/CalendarModuleManifest.php';
        if (is_file($calendarManifest)) {
            $manifestFiles[] = $calendarManifest;
        }
        $manifestFiles = array_values(array_unique($manifestFiles));
        sort($manifestFiles, SORT_STRING);

        $contributors = [];
        $seenClasses = [];
        $psr4Map = self::workspacePsr4Map($root);
        $autoloader = static function (string $class) use ($psr4Map): void {
            foreach ($psr4Map as $prefix => $baseDirs) {
                if (!str_starts_with($class, $prefix)) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                foreach ($baseDirs as $baseDir) {
                    $candidate = $baseDir.$relative;
                    if (is_file($candidate)) {
                        require_once $candidate;
                        return;
                    }
                }
            }
        };

        spl_autoload_register($autoloader);
        try {
            foreach ($manifestFiles as $file) {
                $fqcn = self::extractDeclaredClass($file);
                if ($fqcn === null) {
                    if ($strict) {
                        throw new RuntimeException(sprintf('Unable to extract manifest class from "%s".', $file));
                    }
                    continue;
                }
                if (!class_exists($fqcn)) {
                    require_once $file;
                }
                if (!class_exists($fqcn)) {
                    if ($strict) {
                        throw new RuntimeException(sprintf('Manifest class "%s" could not be loaded from "%s".', $fqcn, $file));
                    }
                    continue;
                }

                $ref = new ReflectionClass($fqcn);
                if ($ref->isAbstract() || $ref->isInterface() || !$ref->implementsInterface(ModuleManifest::class)) {
                    if ($strict) {
                        throw new RuntimeException(sprintf('Class "%s" in "%s" is not a concrete ModuleManifest implementation.', $fqcn, $file));
                    }
                    continue;
                }

                $ctor = $ref->getConstructor();
                if ($ctor !== null && $ctor->getNumberOfRequiredParameters() > 0) {
                    if ($strict) {
                        throw new RuntimeException(sprintf('Manifest "%s" requires constructor parameters and cannot be instantiated.', $fqcn));
                    }
                    continue;
                }

                /** @var ModuleManifest $manifest */
                $manifest = $ref->newInstance();
                $moduleName = self::moduleNameFromFqcn($fqcn);

                if (!isset($ownershipMap[$moduleName])) {
                    $domains = $manifest->ownedSchemas();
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

                    if (!class_exists($contributorClass)) {
                        if ($strict) {
                            throw new RuntimeException(sprintf(
                                'PermissionCatalogContributor "%s" declared by "%s" could not be loaded.',
                                $contributorClass,
                                $fqcn,
                            ));
                        }
                        continue;
                    }

                    $cRef = new ReflectionClass($contributorClass);
                    $cCtor = $cRef->getConstructor();
                    if ($cCtor !== null && $cCtor->getNumberOfRequiredParameters() > 0) {
                        if ($strict) {
                            throw new RuntimeException(sprintf(
                                'PermissionCatalogContributor "%s" requires constructor parameters and cannot be instantiated.',
                                $contributorClass,
                            ));
                        }
                        continue;
                    }
                    $instance = $cRef->newInstance();
                    if (!$instance instanceof PermissionCatalogContributor) {
                        if ($strict) {
                            throw new RuntimeException(sprintf(
                                'Contributor "%s" declared by "%s" does not implement PermissionCatalogContributor.',
                                $contributorClass,
                                $fqcn,
                            ));
                        }
                        continue;
                    }
                    $contributors[] = $instance;
                }
            }
        } finally {
            spl_autoload_unregister($autoloader);
        }

        return [$contributors, $ownershipMap];
    }

    /**
     * @return array<string, list<string>>
     */
    private static function workspacePsr4Map(string $root): array
    {
        $map = [];
        $composerFiles = glob($root.'/modules/*/*/composer.json') ?: [];
        sort($composerFiles, SORT_STRING);

        foreach ($composerFiles as $composerFile) {
            $raw = file_get_contents($composerFile);
            if (!is_string($raw)) {
                continue;
            }
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            $psr4 = $decoded['autoload']['psr-4'] ?? null;
            if (!is_array($psr4)) {
                continue;
            }
            $moduleDir = dirname($composerFile);
            foreach ($psr4 as $namespace => $paths) {
                if (!is_string($namespace) || $namespace === '') {
                    continue;
                }
                $prefix = rtrim($namespace, '\\').'\\';
                foreach ((array) $paths as $relPath) {
                    if (is_string($relPath) && $relPath !== '') {
                        $map[$prefix][] = $moduleDir.'/'.trim($relPath, '/').'/';
                    }
                }
            }
        }

        uksort($map, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $map;
    }

    public static function writeCatalogArtifacts(
        CompiledPermissionCatalog $catalog,
        string $phpCachePath,
        string $jsonManifestPath,
    ): void {
        $payload = $catalog->toArray();
        $phpContent = "<?php\n\ndeclare(strict_types=1);\n\nreturn ".var_export($payload, true).";\n";

        $canonicalizer = new JcsCanonicalizer();
        $jsonPayload = ['$schema' => '../schemas/access-catalog.schema.json'] + $payload;
        $canonicalJson = $canonicalizer->canonicalizeValue($jsonPayload, zeroFloat: true);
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
