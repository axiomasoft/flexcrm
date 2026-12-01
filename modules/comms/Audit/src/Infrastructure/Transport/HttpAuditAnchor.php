<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Transport;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexCrm\Modules\Audit\Contracts\AuditAnchor;
use Illuminate\Http\Client\Factory;
use RuntimeException;

final readonly class HttpAuditAnchor implements AuditAnchor
{
    public function __construct(
        private Factory $http,
        private FileSecrets $secrets,
        private ConnectionHygiene $hygiene,
        private string $url,
    ) {}

    public function anchor(string $operationId, string $head, array $signature): string
    {
        $this->hygiene->assertIdle();
        if (parse_url($this->url, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('An HTTPS audit transparency anchor is required.');
        }

        $response = $this->http->withToken(trim($this->secrets->read('anchor-token')))
            ->withOptions(['allow_redirects' => false])->connectTimeout(2)->timeout(5)->acceptJson()
            ->withHeaders(['Idempotency-Key' => $operationId])
            ->put($this->url, ['operation_id' => $operationId, 'signed_head_jcs' => $head] + $signature);
        $ref = $response->json('anchor_ref');
        if (!$response->successful() || $response->json('operation_id') !== $operationId
            || $response->json('signed_head_sha256') !== hash('sha256', $head)
            || !is_string($ref) || $ref === '' || strlen($ref) > 1024) {
            throw new RuntimeException('Transparency anchor did not acknowledge the signed audit head.');
        }

        return $ref;
    }
}
