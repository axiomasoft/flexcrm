<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\LibreOffice;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

final readonly class RendererSandbox
{
    private const int PROCESS_LIMIT = 402_653_184;
    private const int WORKER_LIMIT = 1_879_048_192;
    private const int SCRATCH_LIMIT = 536_870_912;

    public function __construct(private ConnectionHygiene $hygiene) {}

    /** @param list<string> $command @param array<string,string> $files */
    public function run(array $command, array $files, int $outputLimit): string
    {
        $this->hygiene->assertIdle();
        for ($slot = 1; $slot <= 2; ++$slot) {
            $root = '/run/flexcrm-render/slot-'.$slot;
            $lock = @fopen($root.'/.lock', 'r+');
            if ($lock === false) {
                continue;
            }
            try {
                if (!flock($lock, LOCK_EX | LOCK_NB)) {
                    continue;
                }

                return $this->execute($root, $slot, $command, $files, $outputLimit);
            } finally {
                fclose($lock);
            }
        }
        throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503);
    }

    /** @param list<string> $command @param array<string,string> $files */
    private function execute(string $root, int $slot, array $command, array $files, int $limit): string
    {
        $cgroup = $this->cgroup($slot);
        if (!$this->noExecTmpfs($root)) {
            throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503);
        }
        $work = $root.'/job-'.bin2hex(random_bytes(16));
        if (!mkdir($work, 0700)) {
            throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503);
        }
        try {
            if (!mkdir($work.'/input', 0700) || !mkdir($work.'/tmp', 0700)) {
                throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503);
            }
            foreach ($files as $name => $contents) {
                if (preg_match('/\A[a-z0-9._-]+\z/', $name) !== 1 || $name === '.' || $name === '..'
                    || file_put_contents($work.'/input/'.$name, $contents) !== strlen($contents)) {
                    throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503);
                }
            }
            $officePath = realpath('/usr/local/libexec/libreoffice');
            $officeMount = [];
            if (is_string($officePath) && preg_match('~\A(/opt/libreoffice[0-9.]+)/program/soffice\z~', $officePath, $match) === 1) {
                $officeMount = ['--ro-bind', $match[1], $match[1]];
            }
            $process = new Process([
                '/usr/bin/timeout', '--signal=KILL', '60s',
                '/bin/sh', '-ec', 'printf "%s\n" "$$" > "$1/cgroup.procs"; shift; exec "$@"', '--', $cgroup,
                '/usr/bin/setpriv', '--no-new-privs', '/usr/bin/bwrap',
                '--unshare-all', '--disable-userns', '--die-with-parent', '--new-session', '--cap-drop', 'ALL',
                '--clearenv', '--setenv', 'PATH', '/usr/local/bin:/usr/bin:/bin', '--setenv', 'HOME', '/tmp',
                '--setenv', 'TMPDIR', '/tmp', '--setenv', 'LANG', 'C.UTF-8',
                '--ro-bind', '/usr', '/usr', '--ro-bind', '/bin', '/bin',
                '--ro-bind-try', '/lib', '/lib', '--ro-bind-try', '/lib64', '/lib64',
                ...$officeMount, '--ro-bind-try', '/etc/fonts', '/etc/fonts', '--proc', '/proc', '--dev', '/dev',
                '--ro-bind', $work.'/input', '/work/job',
                '--ro-bind', dirname(__DIR__).'/Ooxml/ooxml-merge', '/renderer/merge',
                '--bind', $work.'/tmp', '/tmp', '--chdir', '/work/job', '--remount-ro', '/',
                '--', '/usr/local/libexec/flexcrm-render-offline', ...$command,
            ], timeout: 60);
            $output = '';
            try {
                $process->run(static function (string $type, string $chunk) use ($process, &$output, $limit): void {
                    $process->clearOutput();
                    $process->clearErrorOutput();
                    if ($type === Process::OUT) {
                        if (strlen($output) + strlen($chunk) > $limit) {
                            throw DocumentTemplatesProblems::fromCode('render_output_size_exceeded');
                        }
                        $output .= $chunk;
                    }
                });
            } catch (ProcessTimedOutException) {
                throw DocumentTemplatesProblems::fromCode('render_timeout', 503);
            } finally {
                $process->stop(0, 9);
                $this->terminate($cgroup);
            }
            if ($process->getExitCode() === 42) {
                throw DocumentTemplatesProblems::fromCode('template_security_violation');
            }
            if (!$process->isSuccessful() || $output === '') {
                throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503);
            }

            return $output;
        } finally {
            $this->remove($work);
        }
    }

    private function cgroup(int $slot): string
    {
        $worker = '/sys/fs/cgroup';
        $leaf = $worker.'/flexcrm-render-'.$slot;
        foreach ([$worker.'/memory.max' => self::WORKER_LIMIT, $leaf.'/memory.max' => self::PROCESS_LIMIT,
            $leaf.'/memory.swap.max' => 0, $leaf.'/pids.max' => 64] as $path => $limit) {
            $value = @file_get_contents($path);
            if ($value === false || !ctype_digit($value = trim($value)) || (int) $value > $limit) {
                throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503);
            }
        }
        if (@file_get_contents($leaf.'/cgroup.procs') !== '') {
            throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503);
        }

        return $leaf;
    }

    private function terminate(string $cgroup): void
    {
        if (@file_get_contents($cgroup.'/cgroup.procs') === '') {
            return;
        }
        if (@file_put_contents($cgroup.'/cgroup.kill', '1') !== 1) {
            throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503);
        }
        $deadline = hrtime(true) + 1_000_000_000;
        do {
            if (@file_get_contents($cgroup.'/cgroup.procs') === '') {
                return;
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503);
    }

    private function noExecTmpfs(string $root): bool
    {
        foreach (@file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES) ?: [] as $mount) {
            [$details, $filesystem] = explode(' - ', $mount, 2);
            $fields = explode(' ', $details);
            if (($fields[4] ?? '') !== $root || !str_starts_with($filesystem, 'tmpfs ')) {
                continue;
            }
            $options = explode(',', $fields[5]);
            $size = disk_total_space($root);

            return in_array('noexec', $options, true) && in_array('nosuid', $options, true)
                && in_array('nodev', $options, true) && $size !== false && $size <= self::SCRATCH_LIMIT;
        }

        return false;
    }

    private function remove(string $path): void
    {
        // The rendered document may have caused the tool to create links. Never follow them.
        if (is_dir($path) && !is_link($path)) {
            foreach (new \FilesystemIterator($path) as $entry) {
                $this->remove($entry->getPathname());
            }
            rmdir($path);
        } else {
            unlink($path);
        }
    }
}
