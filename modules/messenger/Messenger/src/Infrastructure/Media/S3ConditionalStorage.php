<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Media;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Ports\ContentAddressedStorage;
use FlexCrm\Modules\Messenger\Domain\VaulterUploadSession;

final readonly class S3ConditionalStorage implements ContentAddressedStorage
{
    public function __construct(private string $origin, private ConnectionHygiene $hygiene) {}

    public function put(VaulterUploadSession $session, string $objectKey, string $path, int $size): bool
    {
        $this->hygiene->assertIdle();
        $url = parse_url($session->uploadUrl);
        $origin = parse_url($this->origin);
        if (!is_array($url) || !is_array($origin) || ($url['scheme'] ?? null) !== 'https'
            || ($origin['scheme'] ?? null) !== 'https' || !isset($url['host'], $origin['host'])
            || strcasecmp($url['host'], $origin['host']) !== 0 || ($url['port'] ?? 443) !== ($origin['port'] ?? 443)
            || isset($url['user']) || isset($url['pass']) || isset($url['fragment']) || !isset($url['query'])
            || ($url['path'] ?? '') !== rtrim($origin['path'] ?? '', '/').'/'.$objectKey) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.cas_unavailable', 'Object storage upload URL is invalid.', legacyCode: 'cas_unavailable');
        }

        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.unreadable_upload', 'Upload file could not be opened.', legacyCode: 'unreadable_upload');
        }
        try {
            $handle = curl_init($session->uploadUrl);
            if ($handle === false) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.cas_unavailable', 'Object storage client initialization failed.', legacyCode: 'cas_unavailable');
            }
            curl_setopt_array($handle, [
                CURLOPT_UPLOAD => true,
                CURLOPT_INFILE => $stream,
                CURLOPT_INFILESIZE => $size,
                CURLOPT_PROTOCOLS_STR => 'HTTPS',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT_MS => 2000,
                CURLOPT_TIMEOUT_MS => 25000,
                CURLOPT_WRITEFUNCTION => static fn ($handle, string $data): int => strlen($data),
                CURLOPT_HTTPHEADER => [
                    'If-None-Match: *',
                    'x-amz-checksum-sha256: '.base64_encode(hex2bin($session->pointer->blobRef)),
                ],
            ]);
            $success = curl_exec($handle);
            $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        } finally {
            fclose($stream);
        }

        if ($success === false || !in_array($status, [200, 201, 204, 412], true)) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.cas_unavailable', 'Object storage upload failed.', legacyCode: 'cas_unavailable');
        }

        return $status !== 412;
    }
}
