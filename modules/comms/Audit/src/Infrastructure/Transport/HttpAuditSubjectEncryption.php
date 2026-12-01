<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Transport;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexCrm\Modules\Audit\Contracts\AuditSubjectEncryption;
use Illuminate\Http\Client\Factory;
use RuntimeException;

final readonly class HttpAuditSubjectEncryption implements AuditSubjectEncryption
{
    public function __construct(
        private Factory $http,
        private FileSecrets $secrets,
        private ConnectionHygiene $hygiene,
        private string $url,
    ) {}

    public function encrypt(string $operationId, string $accountId, string $subjectId, array $diff): array
    {
        $this->hygiene->assertIdle();
        if (parse_url($this->url, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('Subject encryption requires an HTTPS KMS adapter.');
        }

        $response = $this->http->withToken(trim($this->secrets->read('kms-token')))
            ->withOptions(['allow_redirects' => false])->connectTimeout(2)->timeout(5)->acceptJson()
            ->withHeaders(['Idempotency-Key' => "{$accountId}:{$operationId}"])
            ->put($this->url, [
                'operation_id' => $operationId, 'account_id' => $accountId, 'subject_id' => $subjectId, 'diff' => $diff,
            ]);
        $key = $response->json('pii_subject_key_id');
        $ciphertext = $response->json('pii_diff_ciphertext');
        if (!$response->successful() || $response->json('operation_id') !== $operationId
            || $response->json('account_id') !== $accountId || $response->json('subject_id') !== $subjectId
            || !is_string($key) || !is_string($ciphertext)) {
            throw new RuntimeException('Audit subject encryption failed.');
        }

        return ['pii_subject_key_id' => $key, 'pii_diff_ciphertext' => $ciphertext];
    }
}
