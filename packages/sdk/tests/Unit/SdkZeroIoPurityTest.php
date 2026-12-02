<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Tests\Unit;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Ring 1 purity law (`ADR-N01`, `CF-01`): `packages/sdk/src` performs ZERO I/O and binds to ZERO
 * framework/runtime facilities. Enforced by `token_get_all()` analysis (comments are ignored,
 * string literals are scanned for dynamically resolved framework classes).
 */
final class SdkZeroIoPurityTest extends TestCase
{
    /**
     * Forbidden namespace prefixes (lowercase, without leading backslash).
     */
    private const array FORBIDDEN_NAMESPACE_PREFIXES = [
        'illuminate\\',
        'laravel\\',
        'symfony\\',
        'pdo\\',
        'predis\\',
        'guzzlehttp\\',
        'psr\\http\\',
        'psr\\log\\',
        'psr\\container\\',
        'psr\\clock\\',
    ];

    /**
     * Forbidden I/O / runtime class names (lowercase, fully qualified without leading backslash).
     */
    private const array FORBIDDEN_CLASSES = [
        'pdo',
        'pdostatement',
        'pdoexception',
        'redis',
        'rediscluster',
        'redisexception',
        'redissentinel',
        'relay',
        'curlhandle',
        'curlmultihandle',
        'mysqli',
        'memcached',
        'splfileobject',
        'splfileinfo',
        'spltempfileobject',
        'directoryiterator',
        'filesystemiterator',
        'recursivedirectoryiterator',
        'globiterator',
        'soapclient',
    ];

    /**
     * Forbidden I/O, process, environment and clock functions (lowercase).
     */
    private const array FORBIDDEN_FUNCTIONS = [
        'file_get_contents', 'file_put_contents', 'fopen', 'fwrite', 'fputs', 'fread', 'fgets', 'fgetcsv',
        'fputcsv', 'fclose', 'fflush', 'ftruncate', 'flock', 'file', 'readfile', 'tmpfile', 'tempnam',
        'unlink', 'mkdir', 'rmdir', 'rename', 'copy', 'touch', 'chmod', 'chown', 'symlink', 'link',
        'glob', 'scandir', 'opendir', 'readdir', 'is_file', 'is_dir', 'file_exists', 'is_readable',
        'is_writable', 'filesize', 'filemtime', 'realpath', 'parse_ini_file', 'move_uploaded_file',
        'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec', 'mail',
        'fsockopen', 'pfsockopen', 'gethostbyname', 'dns_get_record', 'header', 'setcookie',
        'session_start', 'error_log', 'syslog', 'getenv', 'putenv', 'ini_set', 'set_time_limit',
        'time', 'hrtime', 'microtime', 'date', 'gmdate', 'mktime', 'strtotime', 'sleep', 'usleep',
        'random_bytes', 'random_int', 'mt_rand', 'rand', 'uniqid', 'spl_autoload_register',
        'var_dump', 'print_r', 'printf', 'error_reporting',
    ];

    /**
     * Forbidden function families (lowercase prefixes).
     */
    private const array FORBIDDEN_FUNCTION_PREFIXES = [
        'curl_', 'socket_', 'stream_', 'mysqli_', 'pg_', 'ftp_', 'apcu_', 'posix_', 'pcntl_', 'shm_', 'sem_', 'msg_',
    ];

    private const array FORBIDDEN_VARIABLES = [
        '$_ENV', '$_SERVER', '$_GET', '$_POST', '$_COOKIE', '$_FILES', '$_REQUEST', '$_SESSION', '$GLOBALS',
    ];

    /**
     * Common English words that are only forbidden in string literals when used as callbacks.
     */
    private const array AMBIGUOUS_CALLBACK_ONLY_FUNCTIONS = [
        'file', 'date', 'time', 'mail', 'copy', 'link', 'header', 'system', 'exec', 'sleep', 'rand',
    ];

    /**
     * Higher-order functions/methods whose string arguments may invoke a callback.
     */
    private const array CALLBACK_ACCEPTING_FUNCTIONS = [
        'array_map', 'array_filter', 'array_reduce', 'array_walk', 'array_walk_recursive',
        'array_udiff', 'array_uintersect', 'usort', 'uasort', 'uksort',
        'call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array',
        'fromcallable', 'preg_replace_callback', 'register_shutdown_function', 'register_tick_function',
        'set_error_handler', 'set_exception_handler', 'spl_autoload_register', 'ob_start', 'iterator_apply',
    ];

    /**
     * Source files that the card mandates (S00: non-empty evidence).
     */
    private const array EXPECTED_SOURCE_FILES = [
        'ModuleManifest.php',
        'VerticalModuleContract.php',
        'FederatedModuleContract.php',
        'Attributes/HttpMethod.php',
        'Attributes/IdempotencyPolicy.php',
        'Attributes/HitlPolicy.php',
        'Attributes/Operation.php',
        'Attributes/ExposeRest.php',
        'Attributes/ExposeWire.php',
        'Attributes/ExposeMcp.php',
        'Attributes/RequiresEntitlement.php',
        'Attributes/RequiresPermission.php',
        'Attributes/FromRoute.php',
        'Attributes/FromQuery.php',
        'Operations/OperationContext.php',
        'Operations/OperationDescriptor.php',
        'Operations/JsonSchemaValueObject.php',
        'Events/ConsumerRegistration.php',
        'ValueObjects/UuidV7.php',
        'ValueObjects/MoneyString.php',
        'ValueObjects/DateRangeValue.php',
    ];

    public function test_all_mandated_sdk_source_files_exist(): void
    {
        $sources = $this->sdkSourceFiles();

        foreach (self::EXPECTED_SOURCE_FILES as $relative) {
            self::assertArrayHasKey($relative, $sources, sprintf('Missing mandated SDK source file %s.', $relative));
        }
    }

    public function test_every_sdk_source_file_is_zero_io(): void
    {
        $sources = $this->sdkSourceFiles();
        self::assertGreaterThanOrEqual(count(self::EXPECTED_SOURCE_FILES), count($sources));

        foreach ($sources as $relative => $code) {
            self::assertSame(
                [],
                self::findZeroIoViolations($code),
                sprintf('packages/sdk/src/%s violates the zero-I/O purity law.', $relative),
            );
        }
    }

    public function test_every_sdk_source_file_declares_strict_types(): void
    {
        foreach ($this->sdkSourceFiles() as $relative => $code) {
            self::assertMatchesRegularExpression(
                '/^<\?php\s+declare\(strict_types=1\);/',
                $code,
                sprintf('packages/sdk/src/%s must start with declare(strict_types=1).', $relative),
            );
        }
    }

    public function test_sdk_composer_declares_canonical_zero_io_dependencies(): void
    {
        $path = dirname(__DIR__, 2).'/composer.json';
        $raw = file_get_contents($path);
        self::assertIsString($raw);

        $manifest = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        self::assertSame('axiomasoft/flex-sdk', $manifest['name'] ?? null);
        self::assertSame('library', $manifest['type'] ?? null);
        self::assertSame('1.0.0', $manifest['version'] ?? null);
        self::assertArrayNotHasKey('conflict', $manifest, 'packages/sdk must not declare conflict on illuminate/*.');

        $require = $manifest['require'] ?? null;
        self::assertIsArray($require);
        $keys = array_keys($require);
        sort($keys);
        self::assertSame(
            ['axiomasoft/flex-kernel', 'ext-json', 'php'],
            $keys,
            'packages/sdk require set must match §6 canonical synchronization (php, ext-json, axiomasoft/flex-kernel).',
        );
        self::assertSame('^8.4 || ^8.5 || ^8.6', $require['php']);
        self::assertSame('*', $require['ext-json']);
        self::assertSame('@dev', $require['axiomasoft/flex-kernel']);

        $autoload = $manifest['autoload'] ?? null;
        $autoloadDev = $manifest['autoload-dev'] ?? null;
        self::assertIsArray($autoload);
        self::assertIsArray($autoloadDev);
        self::assertSame(['FlexCrm\\Sdk\\' => 'src/'], $autoload['psr-4'] ?? null);
        self::assertSame(['FlexCrm\\Sdk\\Tests\\' => 'tests/'], $autoloadDev['psr-4'] ?? null);
    }

    public function test_pure_snippet_passes_the_checker(): void
    {
        $this->assertSourceIsZeroIo(<<<'PHP'
            <?php
            declare(strict_types=1);
            namespace Fixture;
            // Comments mentioning PDO, Redis, getenv() or file_get_contents() are not code.
            final readonly class Pure
            {
                public function __construct(public string $file, public int $time) {}
                public function exec(string $date): string { $scope = 'system'; return strtoupper($date.$scope); }
                public static function make(): self { return new self(file: 'a', time: 1); }
            }
            PHP);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function impureSnippets(): iterable
    {
        yield 'facade import' => ["<?php\nuse Illuminate\\Support\\Facades\\DB;\nDB::select('select 1');\n"];
        yield 'new PDO' => ["<?php\n\$pdo = new \\PDO('pgsql:host=db');\n"];
        yield 'file_get_contents' => ["<?php\n\$x = file_get_contents('/etc/hosts');\n"];
        yield 'getenv' => ["<?php\n\$x = getenv('APP_KEY');\n"];
        yield 'fully qualified getenv' => ["<?php\n\$x = \\getenv('APP_KEY');\n"];
        yield 'use function getenv' => ["<?php\nuse function getenv;\n"];
        yield 'redis' => ["<?php\nfunction f(\\Redis \$r): void {}\n"];
        yield 'pdo namespace' => ["<?php\nuse Pdo\\Pgsql;\n"];
        yield 'laravel namespace' => ["<?php\nuse Laravel\\Octane\\Octane;\n"];
        yield 'symfony namespace' => ["<?php\nuse Symfony\\Component\\Process\\Process;\n"];
        yield 'curl family' => ["<?php\n\$h = curl_init('https://example.test');\n"];
        yield 'fopen' => ["<?php\n\$h = fopen('php://memory', 'rb');\n"];
        yield 'fwrite' => ["<?php\nfwrite(STDOUT, 'x');\n"];
        yield 'exec' => ["<?php\nexec('ls');\n"];
        yield 'shell_exec' => ["<?php\nshell_exec('ls');\n"];
        yield 'proc_open' => ["<?php\nproc_open('ls', [], \$pipes);\n"];
        yield 'putenv' => ["<?php\nputenv('A=1');\n"];
        yield 'env superglobal' => ["<?php\n\$x = \$_ENV['A'];\n"];
        yield 'server superglobal' => ["<?php\n\$x = \$_SERVER['REQUEST_URI'];\n"];
        yield 'wall clock' => ["<?php\n\$x = time();\n"];
        yield 'monotonic clock' => ["<?php\n\$x = hrtime(true);\n"];
        yield 'backtick shell' => ["<?php\n\$x = `ls`;\n"];
        yield 'include' => ["<?php\nrequire __DIR__.'/x.php';\n"];
        yield 'dynamic facade string' => ["<?php\n\$c = 'Illuminate\\\\Support\\\\Facades\\\\Cache';\n"];
        yield 'string callback file_get_contents' => ["<?php\n\$x = array_map('file_get_contents', \$paths);\n"];
        yield 'string callback fully qualified fopen' => ["<?php\n\$x = array_map('\\\\fopen', \$paths);\n"];
        yield 'string callback system in usort' => ["<?php\nusort(\$items, 'system');\n"];
        yield 'string callback curl_init' => ["<?php\n\$fn = 'curl_init';\n\$fn('https://example.test');\n"];
        yield 'echo output' => ["<?php\necho 'x';\n"];
    }

    #[DataProvider('impureSnippets')]
    public function test_checker_rejects_impure_snippet(string $code): void
    {
        self::assertNotSame([], self::findZeroIoViolations($code));

        $failed = false;
        try {
            $this->assertSourceIsZeroIo($code);
        } catch (AssertionFailedError) {
            $failed = true;
        }

        self::assertTrue($failed, 'assertSourceIsZeroIo() must fail on an impure snippet.');
    }

    private function assertSourceIsZeroIo(string $phpCode): void
    {
        $violations = self::findZeroIoViolations($phpCode);

        self::assertSame([], $violations, 'Zero-I/O violations: '.implode(', ', $violations));
    }

    /**
     * Pure token-level purity checker.
     *
     * @return list<string>
     */
    private static function findZeroIoViolations(string $phpCode): array
    {
        $tokens = array_values(array_filter(
            token_get_all($phpCode),
            static fn (array|string $token): bool => ! is_array($token)
                || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true),
        ));

        $violations = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (! is_array($token)) {
                if ($token === '`') {
                    $violations[] = 'backtick shell execution';
                }

                continue;
            }

            [$id, $text] = $token;

            if (in_array($id, [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_EVAL, T_ECHO, T_PRINT, T_INLINE_HTML], true)) {
                $violations[] = strtolower($text);

                continue;
            }

            if ($id === T_VARIABLE) {
                if (in_array($text, self::FORBIDDEN_VARIABLES, true)) {
                    $violations[] = $text;
                }

                continue;
            }

            if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
                $literal = ltrim(strtolower(str_replace('\\\\', '\\', trim($text, '\'"'))), '\\');
                foreach (self::FORBIDDEN_NAMESPACE_PREFIXES as $prefix) {
                    if (str_starts_with($literal, $prefix)) {
                        $violations[] = 'string reference to '.$prefix;
                    }
                }

                if ($id === T_CONSTANT_ENCAPSED_STRING && self::isForbiddenFunction($literal)) {
                    if (
                        ! in_array($literal, self::AMBIGUOUS_CALLBACK_ONLY_FUNCTIONS, true)
                        || self::isCallbackInvocationContext($tokens, $i)
                    ) {
                        $violations[] = 'string callback/reference to '.$literal;
                    }
                }

                continue;
            }

            if (! in_array($id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)) {
                continue;
            }

            $name = strtolower(ltrim($text, '\\'));
            if ($id === T_NAME_RELATIVE) {
                $name = substr($name, strlen('namespace\\'));
            }

            if ($id === T_STRING && self::isMemberOrDeclarationName($tokens, $i)) {
                continue;
            }

            foreach (self::FORBIDDEN_NAMESPACE_PREFIXES as $prefix) {
                if (str_starts_with($name.'\\', $prefix) || str_starts_with($name, $prefix)) {
                    $violations[] = $text;

                    continue 2;
                }
            }

            if (in_array($name, self::FORBIDDEN_CLASSES, true)) {
                $violations[] = $text;

                continue;
            }

            if (str_contains($name, '\\')) {
                continue;
            }

            if (self::isForbiddenFunction($name)) {
                $violations[] = $text;
            }
        }

        return $violations;
    }

    /**
     * True when the T_STRING at $index names a member (`->x`, `?->x`, `::x`), a declaration
     * (`function x`, `const X`, `case X`) or a named argument / label (`x:`), i.e. not a symbol
     * reference. `use function x;` imports are still treated as references.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function isMemberOrDeclarationName(array $tokens, int $index): bool
    {
        $previous = $tokens[$index - 1] ?? null;
        $next = $tokens[$index + 1] ?? null;
        $previousId = is_array($previous) ? $previous[0] : $previous;

        if ($next === ':') {
            return true;
        }

        if ($previousId === T_FUNCTION || $previousId === T_CONST) {
            $beforePrevious = $tokens[$index - 2] ?? null;

            return ! (is_array($beforePrevious) && $beforePrevious[0] === T_USE);
        }

        return in_array($previousId, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_CASE], true);
    }

    private static function isForbiddenFunction(string $name): bool
    {
        if (in_array($name, self::FORBIDDEN_FUNCTIONS, true)) {
            return true;
        }

        foreach (self::FORBIDDEN_FUNCTION_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function isCallbackInvocationContext(array $tokens, int $index): bool
    {
        $next = $tokens[$index + 1] ?? null;
        if ($next === '(') {
            return true;
        }

        $depth = 0;
        for ($j = $index - 1; $j >= 1; $j--) {
            $token = $tokens[$j];
            if ($token === ')' || $token === ']') {
                $depth++;
                continue;
            }
            if ($token === '(' || $token === '[') {
                if ($depth === 0) {
                    if ($token !== '(') {
                        return false;
                    }
                    $callee = $tokens[$j - 1];
                    if (is_array($callee) && in_array($callee[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                        $calleeName = strtolower(ltrim($callee[1], '\\'));
                        $shortPos = strrpos($calleeName, '\\');
                        $short = $shortPos === false ? $calleeName : substr($calleeName, $shortPos + 1);

                        return in_array($short, self::CALLBACK_ACCEPTING_FUNCTIONS, true);
                    }

                    return false;
                }
                $depth--;
            }
        }

        return false;
    }

    /**
     * @return array<string, string> relative path => source code
     */
    private function sdkSourceFiles(): array
    {
        $root = dirname(__DIR__, 2).'/src';
        self::assertDirectoryExists($root);

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $code = file_get_contents($file->getPathname());
            self::assertIsString($code);
            $files[substr($file->getPathname(), strlen($root) + 1)] = $code;
        }

        ksort($files);
        self::assertNotSame([], $files, 'packages/sdk/src must not be empty.');

        return $files;
    }
}
