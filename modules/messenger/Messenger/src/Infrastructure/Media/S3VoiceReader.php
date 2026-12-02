<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Media;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use RuntimeException;
use Throwable;

final readonly class S3VoiceReader
{
    private const int MAX_BYTES = 25 * 1024 * 1024;

    public function __construct(
        private string $origin,
        private string $region,
        private FileSecrets $secrets,
        private ConnectionHygiene $hygiene,
    ) {}

    /** @return resource */
    public function open(string $objectKey): mixed
    {
        $this->hygiene->assertIdle();
        $origin = parse_url($this->origin);
        if (!is_array($origin) || ($origin['scheme'] ?? null) !== 'https' || !isset($origin['host'])
            || isset($origin['user']) || isset($origin['pass']) || isset($origin['query']) || isset($origin['fragment'])
            || preg_match('#\Acas/[0-9a-f]{32}/[0-9a-f]{2}/[0-9a-f]{64}\z#', $objectKey) !== 1
            || preg_match('/\A[a-z0-9-]+\z/', $this->region) !== 1) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.cas_unavailable', 'Object storage is unavailable.', legacyCode: 'cas_unavailable');
        }

        try {
            $accessKey = trim($this->secrets->read('access_key'));
            $secretKey = trim($this->secrets->read('secret_key'));
        } catch (RuntimeException) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.cas_unavailable', 'Object storage is unavailable.', legacyCode: 'cas_unavailable');
        }
        if ($accessKey === '' || $secretKey === '') {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.cas_unavailable', 'Object storage is unavailable.', legacyCode: 'cas_unavailable');
        }

        $stream = tmpfile();
        if ($stream === false) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.cas_unavailable', 'Object storage is unavailable.', legacyCode: 'cas_unavailable');
        }
        try {
            $handle = curl_init(rtrim($this->origin, '/').'/'.$objectKey);
            if ($handle === false) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.cas_unavailable', 'Object storage is unavailable.', legacyCode: 'cas_unavailable');
            }
            $bytes = 0;
            $configured = curl_setopt_array($handle, [
                CURLOPT_AWS_SIGV4 => 'aws:amz:'.$this->region.':s3',
                CURLOPT_USERNAME => $accessKey,
                CURLOPT_PASSWORD => $secretKey,
                CURLOPT_PROTOCOLS_STR => 'HTTPS',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT_MS => 2000,
                CURLOPT_TIMEOUT_MS => 25000,
                CURLOPT_MAXFILESIZE => self::MAX_BYTES,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($stream, &$bytes): int {
                    $length = strlen($chunk);
                    if ($bytes + $length > self::MAX_BYTES || fwrite($stream, $chunk) !== $length) {
                        return 0;
                    }
                    $bytes += $length;

                    return $length;
                },
            ]);
            if (!$configured || curl_exec($handle) === false || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200
                || $bytes === 0 || !rewind($stream)) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.cas_unavailable', 'Object storage is unavailable.', legacyCode: 'cas_unavailable');
            }

            return $stream;
        } catch (Throwable $failure) {
            fclose($stream);
            throw $failure;
        }
    }
}
