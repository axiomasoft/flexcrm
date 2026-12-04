<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Sandbox;

use Closure;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\DocumentTemplates\Application\Services\FieldRedactor;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use Illuminate\Database\ConnectionInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Hardened `bwrap` + cgroup v2 (`flexcrm_render.slice`) dual-pool renderer sandbox (`ADR-N36`, `S04`).
 *
 * - Root cgroup v2 slice: `/sys/fs/cgroup/flexcrm_render.slice` (`6 144 MiB`, `memory.swap.max = 0`, peak `5 120 MiB`).
 * - Typst 0.13.1 pool: 8 workers, `256 MiB`/slot, `pids.max = 32`, timeout `10s`, `--root`, `--input payload=...`, `--pdf-standard a-2b`.
 * - LibreOffice 26.2.7 pool: 4 workers, `768 MiB`/slot, `pids.max = 64`, timeout `45s`, `-env:UserInstallation=file:///tmp/lo_profile_${SLOT_ID}`,
 *   batches up to 4 `.docx`, returns `202 Accepted` (`queued_async`) when queue depth `> 16`.
 * - Strictly runs with `env -i` outside any DB transaction (`IdleTxGuard` / `TransactionState` / `ConnectionHygiene`).
 */
final readonly class RendererSandbox
{
    public const string CGROUP_SLICE = '/sys/fs/cgroup/flexcrm_render.slice';
    public const int SLICE_MEMORY_MAX_BYTES = 6_442_450_944;   // 6 144 MiB
    public const int SLICE_PEAK_BUDGET_BYTES = 5_368_709_120;  // 5 120 MiB
    public const int SLICE_SWAP_MAX_BYTES = 0;

    public const int TYPST_POOL_WORKERS = 8;
    public const int TYPST_SLOT_MEMORY_BYTES = 268_435_456;    // 256 MiB
    public const int TYPST_PIDS_MAX = 32;
    public const int TYPST_TIMEOUT_SECONDS = 10;
    public const string TYPST_PDF_STANDARD = 'a-2b';

    public const int LIBREOFFICE_POOL_WORKERS = 4;
    public const int LIBREOFFICE_SLOT_MEMORY_BYTES = 805_306_368; // 768 MiB
    public const int LIBREOFFICE_PIDS_MAX = 64;
    public const int LIBREOFFICE_TIMEOUT_SECONDS = 45;
    public const int LIBREOFFICE_MAX_BATCH_SIZE = 4;
    public const int LIBREOFFICE_QUEUE_ASYNC_THRESHOLD = 16;

    /**
     * @param ?Closure(?ConnectionInterface): void $idleTxGuard
     * @param ?Closure(string): (string|false) $cgroupFileReader
     */
    public function __construct(
        private ?ConnectionHygiene $hygiene = null,
        private ?ConnectionInterface $db = null,
        private ?Closure $idleTxGuard = null,
        private ?Closure $cgroupFileReader = null,
    ) {}

    /**
     * Enforces S04 zero-transaction barrier before any sandbox execution.
     */
    public function assertZeroTransactions(): void
    {
        if ($this->idleTxGuard !== null) {
            ($this->idleTxGuard)($this->db);
        }

        if ($this->db !== null && TransactionState::isOpen($this->db)) {
            throw DocumentTemplatesProblems::fromCode(
                'transaction_active_during_io',
                503,
                'S04 violation: RendererSandbox bwrap execution requires DB::transactionLevel() === 0.',
            );
        }

        if (class_exists(\Illuminate\Support\Facades\DB::class, false)) {
            $facadeRoot = \Illuminate\Support\Facades\DB::getFacadeRoot();
            if ($facadeRoot !== null && \Illuminate\Support\Facades\DB::transactionLevel() !== 0) {
                throw DocumentTemplatesProblems::fromCode(
                    'transaction_active_during_io',
                    503,
                    'S04 violation: RendererSandbox bwrap execution requires DB::transactionLevel() === 0.',
                );
            }
        }

        $this->hygiene?->assertIdle();
    }

    /**
     * Returns canonical cgroup v2 limits for either the `typst` or `libreoffice` worker pool.
     *
     * @return array{
     *   slice: string,
     *   slice_memory_max: int,
     *   slice_peak_budget: int,
     *   memory_swap_max: int,
     *   slot_cgroup: string,
     *   memory_max: int,
     *   pids_max: int,
     *   timeout_seconds: int,
     *   workers: int
     * }
     */
    #[\NoDiscard]
    public function cgroupSpec(string $engine, int $slotId): array
    {
        return match ($engine) {
            'typst' => [
                'slice' => self::CGROUP_SLICE,
                'slice_memory_max' => self::SLICE_MEMORY_MAX_BYTES,
                'slice_peak_budget' => self::SLICE_PEAK_BUDGET_BYTES,
                'memory_swap_max' => self::SLICE_SWAP_MAX_BYTES,
                'slot_cgroup' => $this->validateSlot('typst', $slotId, self::TYPST_POOL_WORKERS),
                'memory_max' => self::TYPST_SLOT_MEMORY_BYTES,
                'pids_max' => self::TYPST_PIDS_MAX,
                'timeout_seconds' => self::TYPST_TIMEOUT_SECONDS,
                'workers' => self::TYPST_POOL_WORKERS,
            ],
            'libreoffice' => [
                'slice' => self::CGROUP_SLICE,
                'slice_memory_max' => self::SLICE_MEMORY_MAX_BYTES,
                'slice_peak_budget' => self::SLICE_PEAK_BUDGET_BYTES,
                'memory_swap_max' => self::SLICE_SWAP_MAX_BYTES,
                'slot_cgroup' => $this->validateSlot('lo', $slotId, self::LIBREOFFICE_POOL_WORKERS),
                'memory_max' => self::LIBREOFFICE_SLOT_MEMORY_BYTES,
                'pids_max' => self::LIBREOFFICE_PIDS_MAX,
                'timeout_seconds' => self::LIBREOFFICE_TIMEOUT_SECONDS,
                'workers' => self::LIBREOFFICE_POOL_WORKERS,
            ],
            default => throw DocumentTemplatesProblems::fromCode('invalid_render_request', 422, 'Unsupported sandbox engine: '.$engine),
        };
    }

    /**
     * Validates cgroup v2 hierarchy limits (`memory.max`, `memory.swap.max = 0`, `pids.max`).
     *
     * @param ?callable(string): (string|false) $fileReader
     * @return array{slice: string, slot_cgroup: string, memory_max: int, memory_swap_max: int, pids_max: int}
     */
    #[\NoDiscard]
    public function verifyCgroupLimits(string $engine, int $slotId, ?callable $fileReader = null): array
    {
        $spec = $this->cgroupSpec($engine, $slotId);
        $reader = $fileReader ?? static fn (string $path): string|false => @file_get_contents($path);

        $checks = [
            $spec['slice'].'/memory.max' => $spec['slice_memory_max'],
            $spec['slice'].'/memory.swap.max' => self::SLICE_SWAP_MAX_BYTES,
            $spec['slot_cgroup'].'/memory.max' => $spec['memory_max'],
            $spec['slot_cgroup'].'/memory.swap.max' => self::SLICE_SWAP_MAX_BYTES,
            $spec['slot_cgroup'].'/pids.max' => $spec['pids_max'],
        ];

        foreach ($checks as $path => $limit) {
            $raw = $reader($path);
            if (! is_string($raw)) {
                throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503, 'Missing cgroup control file: '.$path);
            }
            $trimmed = trim($raw);
            if (! ctype_digit($trimmed) || (int) $trimmed > $limit) {
                throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503, 'Cgroup limit exceeded or unbounded at: '.$path);
            }
        }

        return [
            'slice' => $spec['slice'],
            'slot_cgroup' => $spec['slot_cgroup'],
            'memory_max' => $spec['memory_max'],
            'memory_swap_max' => self::SLICE_SWAP_MAX_BYTES,
            'pids_max' => $spec['pids_max'],
        ];
    }

    /**
     * Verifies that `$targetPath` stays strictly inside `$rootDir` (`--root` confinement, anti-traversal).
     */
    #[\NoDiscard]
    public function assertPathWithinRoot(string $rootDir, string $targetPath): string
    {
        if (str_contains($rootDir, "\0") || str_contains($targetPath, "\0") || trim($rootDir) === '' || trim($targetPath) === '') {
            throw DocumentTemplatesProblems::fromCode('template_security_violation', 422, 'Template path contains invalid characters.');
        }

        $normalizedRoot = $this->normalizePosixPath($rootDir);
        if ($normalizedRoot === '' || ! str_starts_with($normalizedRoot, '/')) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation', 422, 'Typst --root must be an absolute normalized path.');
        }

        if (str_starts_with($targetPath, '/')) {
            $normalizedTarget = $this->normalizePosixPath($targetPath);
            if ($normalizedTarget === $normalizedRoot || ! str_starts_with($normalizedTarget, $normalizedRoot.'/')) {
                throw DocumentTemplatesProblems::fromCode('template_security_violation', 422, 'Path escapes Typst --root sandbox boundary.');
            }

            return substr($normalizedTarget, strlen($normalizedRoot) + 1);
        }

        $segments = explode('/', str_replace('\\', '/', $targetPath));
        $clean = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw DocumentTemplatesProblems::fromCode('template_security_violation', 422, 'Path traversal outside --root is forbidden.');
            }
            if (preg_match('/\A[A-Za-z0-9._-]+\z/', $segment) !== 1) {
                throw DocumentTemplatesProblems::fromCode('template_security_violation', 422, 'Unsupported path segment inside sandbox root.');
            }
            $clean[] = $segment;
        }

        if ($clean === []) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation', 422, 'Template path must point to a file inside --root.');
        }

        return implode('/', $clean);
    }

    /**
     * Builds deterministic `env -i bwrap` command for Typst 0.13.1 (`8` workers, `256 MiB`, `pids.max=32`, `10s`, PDF/A-2b).
     *
     * @return list<string>
     */
    #[\NoDiscard]
    public function buildTypstCommand(
        string $rootDir,
        string $sourcePath,
        string $payloadJson,
        int $slotId = 1,
        string $outputPath = '-',
    ): array {
        (void) $this->cgroupSpec('typst', $slotId);
        $normalizedRoot = $this->normalizePosixPath($rootDir);
        $relativeSource = $this->assertPathWithinRoot($normalizedRoot, $sourcePath);

        if ($outputPath !== '-') {
            $relativeOut = $this->assertPathWithinRoot($normalizedRoot, $outputPath);
            $outputArg = '/work/root/'.$relativeOut;
        } else {
            $outputArg = '-';
        }

        return [
            'env',
            '-i',
            'bwrap',
            '--unshare-all',
            '--new-session',
            '--die-with-parent',
            '--clearenv',
            '--setenv', 'PATH', '/usr/local/bin:/usr/bin:/bin',
            '--setenv', 'LANG', 'C.UTF-8',
            '--ro-bind', '/usr', '/usr',
            '--ro-bind', '/bin', '/bin',
            '--ro-bind-try', '/lib', '/lib',
            '--ro-bind-try', '/lib64', '/lib64',
            '--ro-bind', $normalizedRoot, '/work/root',
            '--tmpfs', '/tmp',
            '--proc', '/proc',
            '--dev', '/dev',
            '--chdir', '/work/root',
            '--',
            '/usr/bin/timeout', '--signal=KILL', self::TYPST_TIMEOUT_SECONDS.'s',
            '/usr/local/bin/typst',
            'compile',
            '--pdf-standard', self::TYPST_PDF_STANDARD,
            '--ignore-system-fonts',
            '--font-path', '/usr/share/fonts/flexcrm',
            '--root', '/work/root',
            '--input', 'payload='.$payloadJson,
            '/work/root/'.$relativeSource,
            $outputArg,
        ];
    }

    /**
     * Builds deterministic `env -i bwrap` command for LibreOffice 26.2.7 (`4` workers, `768 MiB`, `pids.max=64`, `45s`, up to `4` `.docx`).
     *
     * @param list<string> $docxPaths
     * @return list<string>
     */
    #[\NoDiscard]
    public function buildLibreOfficeCommand(
        string $rootDir,
        array $docxPaths,
        int $slotId = 1,
        string $outDir = '/tmp/lo_out',
        ?string $hostOutDir = null,
    ): array {
        (void) $this->cgroupSpec('libreoffice', $slotId);
        if ($docxPaths === [] || count($docxPaths) > self::LIBREOFFICE_MAX_BATCH_SIZE) {
            throw DocumentTemplatesProblems::fromCode(
                'invalid_render_request',
                422,
                sprintf('LibreOffice batch size must be between 1 and %d .docx files.', self::LIBREOFFICE_MAX_BATCH_SIZE),
            );
        }

        if (str_contains($outDir, "\0") || ! str_starts_with($outDir, '/tmp/')) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation', 422, 'LibreOffice outdir must reside under /tmp/.');
        }
        $normalizedSandboxOutDir = $this->normalizePosixPath($outDir);

        $normalizedRoot = $this->normalizePosixPath($rootDir);
        $sandboxInputs = [];
        foreach ($docxPaths as $path) {
            $rel = $this->assertPathWithinRoot($normalizedRoot, $path);
            if (! str_ends_with(strtolower($rel), '.docx')) {
                throw DocumentTemplatesProblems::fromCode('unsupported_render_format', 422, 'LibreOffice pool only accepts .docx inputs.');
            }
            $sandboxInputs[] = '/work/root/'.$rel;
        }

        $profileDir = '/tmp/lo_profile_'.$slotId;
        $profileUri = 'file://'.$profileDir;
        $officePath = @realpath('/usr/local/libexec/libreoffice');
        $officeMount = [];
        if (is_string($officePath) && preg_match('~\A(/opt/libreoffice[0-9.]+)/program/soffice\z~', $officePath, $match) === 1) {
            $officeMount = ['--ro-bind', $match[1], $match[1]];
        }

        $outMount = $hostOutDir !== null
            ? ['--bind', $this->normalizePosixPath($hostOutDir), $normalizedSandboxOutDir]
            : ['--dir', $normalizedSandboxOutDir];

        return [
            'env',
            '-i',
            'bwrap',
            '--unshare-all',
            '--new-session',
            '--die-with-parent',
            '--clearenv',
            '--setenv', 'PATH', '/usr/local/bin:/usr/bin:/bin',
            '--setenv', 'HOME', $profileDir,
            '--setenv', 'TMPDIR', $profileDir,
            '--setenv', 'LANG', 'C.UTF-8',
            '--ro-bind', '/usr', '/usr',
            '--ro-bind', '/bin', '/bin',
            '--ro-bind-try', '/lib', '/lib',
            '--ro-bind-try', '/lib64', '/lib64',
            ...$officeMount,
            '--ro-bind-try', '/etc/fonts', '/etc/fonts',
            '--ro-bind', $normalizedRoot, '/work/root',
            '--tmpfs', '/tmp',
            '--dir', $profileDir,
            ...$outMount,
            '--proc', '/proc',
            '--dev', '/dev',
            '--chdir', '/work/root',
            '--',
            '/usr/bin/timeout', '--signal=KILL', self::LIBREOFFICE_TIMEOUT_SECONDS.'s',
            '/usr/local/libexec/libreoffice',
            '-env:UserInstallation='.$profileUri,
            '--headless',
            '--invisible',
            '--nologo',
            '--nodefault',
            '--norestore',
            '--convert-to', 'pdf:writer_pdf_Export:{"SelectPdfVersion":{"type":"long","value":"2"}}',
            '--outdir', $normalizedSandboxOutDir,
            ...$sandboxInputs,
        ];
    }

    /**
     * Executes Typst render after S04 zero-tx check, cgroup v2 verification, and mandatory FLS redaction via `FieldRedactor`.
     *
     * @param array<array-key, mixed> $payload
     * @param array<string, mixed> $flsPolicy
     * @param list<string> $requestedFields
     * @param ?callable(list<string>, int, string): string $executor
     * @param ?callable(string): (string|false) $cgroupReader
     */
    #[\NoDiscard]
    public function renderTypst(
        string $entityType,
        string $rootDir,
        string $sourcePath,
        array $payload,
        array $flsPolicy,
        ?FieldRedactor $redactor = null,
        ?callable $executor = null,
        int $slotId = 1,
        array $requestedFields = [],
        ?callable $cgroupReader = null,
    ): string {
        $this->assertZeroTransactions();

        $cgroup = $this->verifyCgroupLimits('typst', $slotId, $cgroupReader ?? $this->cgroupFileReader);
        $activeRedactor = $redactor ?? new FieldRedactor();
        $payloadJson = $activeRedactor->encodeTypstPayloadInput($entityType, $payload, $flsPolicy, $requestedFields);
        $command = $this->buildTypstCommand($rootDir, $sourcePath, $payloadJson, $slotId);

        return $this->runCommand($command, $cgroup['slot_cgroup'], self::TYPST_TIMEOUT_SECONDS, $executor);
    }

    /**
     * Dispatches a LibreOffice `.docx` batch (`<= 4`). Returns `202 Accepted` (`queued_async`) immediately
     * without blocking FPM workers when pending queue depth `> 16`.
     *
     * @param list<string> $docxPaths
     * @param ?callable(list<string>, int, string): string $executor
     * @param ?callable(string): (string|false) $cgroupReader
     * @return array{
     *   status: string,
     *   http_status: int,
     *   queued_depth: int,
     *   command: ?list<string>,
     *   output: ?string
     * }
     */
    #[\NoDiscard]
    public function renderLibreOfficeBatch(
        string $rootDir,
        array $docxPaths,
        int $pendingQueueDepth = 0,
        ?callable $executor = null,
        int $slotId = 1,
        ?callable $cgroupReader = null,
    ): array {
        $this->assertZeroTransactions();

        if ($docxPaths === [] || count($docxPaths) > self::LIBREOFFICE_MAX_BATCH_SIZE) {
            throw DocumentTemplatesProblems::fromCode(
                'invalid_render_request',
                422,
                sprintf('LibreOffice batch size must be between 1 and %d .docx files.', self::LIBREOFFICE_MAX_BATCH_SIZE),
            );
        }

        if ($pendingQueueDepth > self::LIBREOFFICE_QUEUE_ASYNC_THRESHOLD) {
            return [
                'status' => 'queued_async',
                'http_status' => 202,
                'queued_depth' => $pendingQueueDepth,
                'command' => null,
                'output' => null,
            ];
        }

        $cgroup = $this->verifyCgroupLimits('libreoffice', $slotId, $cgroupReader ?? $this->cgroupFileReader);

        if ($executor !== null) {
            $command = $this->buildLibreOfficeCommand($rootDir, $docxPaths, $slotId);
            $output = $this->runCommand($command, $cgroup['slot_cgroup'], self::LIBREOFFICE_TIMEOUT_SECONDS, $executor);

            return [
                'status' => 'completed',
                'http_status' => 200,
                'queued_depth' => $pendingQueueDepth,
                'command' => $command,
                'output' => $output,
            ];
        }

        $hostOutDir = sys_get_temp_dir().'/flexcrm_lo_out_'.bin2hex(random_bytes(8));
        if (! mkdir($hostOutDir, 0700, true)) {
            throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503, 'Unable to allocate LibreOffice sandbox output directory.');
        }

        try {
            $command = $this->buildLibreOfficeCommand($rootDir, $docxPaths, $slotId, '/tmp/lo_out', $hostOutDir);
            $stdout = $this->runCommand($command, $cgroup['slot_cgroup'], self::LIBREOFFICE_TIMEOUT_SECONDS, null);
            $pdfs = glob($hostOutDir.'/*.pdf') ?: [];
            $renderedBytes = $pdfs !== [] ? (string) file_get_contents($pdfs[0]) : $stdout;

            return [
                'status' => 'completed',
                'http_status' => 200,
                'queued_depth' => $pendingQueueDepth,
                'command' => $command,
                'output' => $renderedBytes,
            ];
        } finally {
            $this->removeDirectory($hostOutDir);
        }
    }

    /**
     * @param list<string> $command
     * @param ?callable(list<string>, int, string): string $executor
     */
    private function runCommand(array $command, string $slotCgroup, int $timeoutSeconds, ?callable $executor): string
    {
        $cgroupCommand = [
            '/bin/sh',
            '-ec',
            'printf "%s\n" "$$" > "$1/cgroup.procs"; shift; exec "$@"',
            '--',
            $slotCgroup,
            ...$command,
        ];

        if ($executor !== null) {
            return (string) $executor($cgroupCommand, $timeoutSeconds, $slotCgroup);
        }

        $process = new Process($cgroupCommand, timeout: $timeoutSeconds);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw DocumentTemplatesProblems::fromCode('render_timeout', 503);
        }

        if (! $process->isSuccessful()) {
            throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503);
        }

        return $process->getOutput();
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;
            if (is_dir($path) && ! is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function validateSlot(string $poolPrefix, int $slotId, int $maxWorkers): string
    {
        if ($slotId < 1 || $slotId > $maxWorkers) {
            throw DocumentTemplatesProblems::fromCode(
                'invalid_render_request',
                422,
                sprintf('Sandbox slot %d out of range [1..%d] for pool %s.', $slotId, $maxWorkers, $poolPrefix),
            );
        }

        return sprintf('%s/%s-%d', self::CGROUP_SLICE, $poolPrefix, $slotId);
    }

    private function normalizePosixPath(string $path): string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw DocumentTemplatesProblems::fromCode('template_security_violation', 422, 'Path traversal in --root is forbidden.');
            }
            $parts[] = $segment;
        }

        return '/'.implode('/', $parts);
    }
}
