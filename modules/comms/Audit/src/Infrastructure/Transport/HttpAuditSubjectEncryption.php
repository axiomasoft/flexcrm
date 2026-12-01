<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Transport;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Client\WireDeadlineBudget;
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

    public function encrypt(string $operationId, string $accountId, string $subjectId, array $diff, ?int $deadlineNs = null): array
    {
        $this->hygiene->assertIdle();
        if (parse_url($this->url, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('Subject encryption requires an HTTPS KMS adapter.');
        }

        $token = trim($this->secrets->read('kms-token'));
        $timeout = $deadlineNs === null ? 5.0 : min(5.0, intdiv($deadlineNs - hrtime(true), 1_000_000) / 1000);
        if ($timeout <= 0) {
            throw WireDeadlineBudget::exceeded();
        }
        $response = $this->http->withToken($token)
            ->withOptions(['allow_redirects' => false])->connectTimeout(min(2.0, $timeout))->timeout($timeout)->acceptJson()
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
