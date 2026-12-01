<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Transport;

use DateTimeImmutable;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Audit\Contracts\AuditArchiveStorage;
use FlexCrm\Modules\Audit\Domain\AuditSignedHead;
use RuntimeException;
use Symfony\Component\Process\Process;

final readonly class AwsAuditArchiveStorage implements AuditArchiveStorage
{
    public function __construct(private ConnectionHygiene $hygiene, private string $bucket, private ?string $endpoint) {}

    public function store(string $key, $archive, string $sha256, DateTimeImmutable $lockUntil): string
    {
        $this->hygiene->assertIdle();
        $path = stream_get_meta_data($archive)['uri'];
        $put = $this->request([
            'put-object', '--bucket', $this->bucket, '--key', $key, '--body', $path, '--if-none-match', '*',
            '--checksum-sha256', base64_encode(AuditSignedHead::digest($sha256)), '--object-lock-mode', 'COMPLIANCE',
            '--object-lock-retain-until-date', $lockUntil->format(DATE_ATOM),
            '--content-type', 'application/zstd',
        ], acceptFailure: true);
        $version = $put['VersionId'] ?? null;
        $actual = $this->head($key, $version);
        $this->assertObject($actual, $sha256, $lockUntil);

        return "s3://{$this->bucket}/{$key}?versionId=".rawurlencode($actual['VersionId']);
    }

    public function verify(string $uri, string $sha256, DateTimeImmutable $lockUntil): void
    {
        $this->hygiene->assertIdle();
        $prefix = 's3://'.$this->bucket.'/';
        if (!str_starts_with($uri, $prefix)) {
            throw new RuntimeException('Audit archive URI does not match its configured bucket.');
        }
        [$key, $version] = array_pad(explode('?versionId=', substr($uri, strlen($prefix)), 2), 2, '');
        $version = rawurldecode($version);
        $actual = $this->head($key, $version);
        $this->assertObject($actual, $sha256, $lockUntil);
        if ($actual['VersionId'] !== $version) {
            throw new RuntimeException('Audit archive object version did not match.');
        }
    }

    private function assertObject(array $actual, string $sha256, DateTimeImmutable $lockUntil): void
    {
        if (($actual['ObjectLockMode'] ?? null) !== 'COMPLIANCE' || empty($actual['VersionId'])
            || $actual['VersionId'] === 'null' || empty($actual['ObjectLockRetainUntilDate'])
            || new DateTimeImmutable($actual['ObjectLockRetainUntilDate']) < $lockUntil
            || new DateTimeImmutable($actual['ObjectLockRetainUntilDate']) <= new DateTimeImmutable()
            || ($actual['ChecksumSHA256'] ?? null) !== base64_encode(AuditSignedHead::digest($sha256))) {
            throw new RuntimeException('Audit archive checksum, object version or compliance retention did not verify.');
        }
    }

    private function head(string $key, ?string $version): array
    {
        $args = ['head-object', '--bucket', $this->bucket, '--key', $key, '--checksum-mode', 'ENABLED'];
        if ($version !== null) {
            array_push($args, '--version-id', $version);
        }

        return $this->request($args);
    }

    private function request(array $args, bool $acceptFailure = false): array
    {
        if (preg_match('/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/', $this->bucket) !== 1
            || ($this->endpoint !== null && parse_url($this->endpoint, PHP_URL_SCHEME) !== 'https')) {
            throw new RuntimeException('Audit archive requires a configured TLS Object Lock bucket.');
        }
        $command = ['aws', '--no-cli-pager', '--output', 'json'];
        if ($this->endpoint !== null) {
            array_push($command, '--endpoint-url', $this->endpoint);
        }
        $process = new Process([...$command, 's3api', ...$args], env: ['AWS_PAGER' => ''], timeout: 900);
        $process->run();
        if (!$process->isSuccessful()) {
            if ($acceptFailure) {
                // A failed or uncertain conditional put is recoverable only if HEAD verifies the same artifact.
                return [];
            }
            throw new RuntimeException('Audit Object Lock request failed.');
        }

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
