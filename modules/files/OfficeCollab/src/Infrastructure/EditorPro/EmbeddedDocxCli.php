<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\OfficeCollab\Contracts\DocxArchiveGuardPort;
use FlexCrm\Modules\OfficeCollab\Contracts\DocxExchangePort;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxLimits;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

final readonly class EmbeddedDocxCli implements DocxExchangePort
{
    public function __construct(
        private DocxArchiveGuardPort $guard,
        private ConnectionHygiene $hygiene,
        private string $node,
        private string $cli,
        private string $scratchRoot,
    ) {}

    public function import(string $job, string $bytes): array
    {
        $this->hygiene->assertIdle();
        $this->guard->assertSafe($bytes);

        return $this->inScratch($job, function (string $file) use ($job, $bytes): array {
            if (file_put_contents($file, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Cannot stage the DOCX input.');
            }
            $response = $this->convert($job, $file, 'import', [
                'docx_path' => $file,
                'quotas' => [
                    'maxEntries' => DocxLimits::ENTRIES,
                    'maxFileBytes' => DocxLimits::BYTES,
                    'maxTotalBytes' => DocxLimits::BYTES,
                    'maxCompressionRatio' => DocxLimits::RATIO,
                ],
                'options' => ['stripSectionAndReviewMetadata' => true],
            ]);
            $document = $response['document'] ?? null;
            if (!is_array($document) || ($document['type'] ?? null) !== 'doc') {
                throw new RuntimeException('DOCX conversion returned an invalid document.');
            }

            return $document;
        });
    }

    public function export(string $job, array $document): string
    {
        $this->hygiene->assertIdle();

        return $this->inScratch($job, function (string $file) use ($job, $document): string {
            $response = $this->convert($job, $file, 'export', ['output_path' => $file, 'document' => $document]);
            $digest = $response['docx_sha256'] ?? null;
            if (($response['docx_path'] ?? null) !== $file || !is_string($digest) || is_link($file) || !is_file($file)) {
                throw new RuntimeException('DOCX conversion returned an invalid output.');
            }
            $bytes = file_get_contents($file, length: DocxLimits::BYTES + 1);
            if (!is_string($bytes) || !hash_equals(hash('sha256', $bytes), $digest)) {
                throw new RuntimeException('DOCX conversion output failed its integrity check.');
            }

            $this->guard->assertSafe($bytes);

            return $bytes;
        });
    }

    /**
     * @template T
     * @param callable(string): T $work
     * @return T
     */
    private function inScratch(string $job, callable $work): mixed
    {
        if (!Str::isUuid($job) || !str_starts_with($this->scratchRoot, '/')
            || !str_starts_with($this->node, '/') || !str_starts_with($this->cli, '/')
            || !is_executable($this->node) || !is_file($this->cli)) {
            throw new RuntimeException('The embedded DOCX converter is unavailable.');
        }

        if (!is_dir($this->scratchRoot) && !@mkdir($this->scratchRoot, 0700, true) && !is_dir($this->scratchRoot)) {
            throw new RuntimeException('The DOCX scratch volume is unavailable.');
        }
        // Each attempt owns its directory, including after a worker restarts during a conversion.
        $directory = rtrim($this->scratchRoot, '/').'/docx-'.$job.'-'.bin2hex(random_bytes(8));
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('Cannot allocate a DOCX scratch directory.');
        }
        $file = $directory.'/document.docx';
        try {
            return $work($file);
        } finally {
            if (is_link($file) || is_file($file)) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    /** @param array<string, mixed> $arguments
     *  @return array<string, mixed>
     */
    private function convert(string $job, string $file, string $operation, array $arguments): array
    {
        $input = json_encode([
            'version' => 1,
            'request_id' => $job,
            'operation' => $operation,
            'profile_id' => DocxLimits::PROFILE,
            ...$arguments,
        ], JSON_THROW_ON_ERROR);
        if (strlen($input) > DocxLimits::BYTES) {
            throw new RuntimeException('DOCX conversion input exceeds the limit.');
        }

        // env execs Node in the same process, so Symfony's timeout signals reach Node directly.
        $process = new Process(
            ['/usr/bin/env', '-i', $this->node, '--max-old-space-size=384', $this->cli],
            dirname($file),
            input: $input."\n",
            timeout: DocxLimits::TIMEOUT_SECONDS,
        );
        $stdout = '';
        $overflow = false;
        try {
            $exit = $process->run(static function (string $type, string $chunk) use (&$stdout, &$overflow, $process): void {
                $process->clearErrorOutput()->clearOutput();
                if ($type === Process::OUT && !$overflow) {
                    $overflow = strlen($stdout) + strlen($chunk) > DocxLimits::BYTES;
                    if (!$overflow) {
                        $stdout .= $chunk;
                    }
                }
            });
        } finally {
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }
        if ($exit !== 0 || $overflow) {
            throw new RuntimeException('The embedded DOCX conversion failed.');
        }
        $response = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($response) || ($response['version'] ?? null) !== 1
            || ($response['request_id'] ?? null) !== $job || ($response['ok'] ?? null) !== true
            || ($response['blocked'] ?? false) !== false) {
            throw new RuntimeException('The embedded DOCX conversion failed.');
        }

        return $response;
    }
}
