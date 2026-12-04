<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use Closure;
use FlexCrm\Modules\DocumentVault\Application\Services\SegmentedSecretStreamCipher;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\UploadSessionRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnforceAppSeat;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnsureScopeContext;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;
use HashContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * TUS `1.0.0` `HEAD`/`PATCH` Data-Plane controller backed by {@see SegmentedSecretStreamCipher}
 * and `IdleTxGuard` (`S04`) with bounded `O(4 MiB)` chunk streaming.
 */
final readonly class HandleTusUploadController
{
    private const array TUS_HEADERS = [
        'Tus-Resumable' => '1.0.0',
        'Cache-Control' => 'private, no-store',
    ];

    public function __construct(
        private UploadSessionRepository $sessions,
        private SegmentedSecretStreamCipher $cipher = new SegmentedSecretStreamCipher(),
        private ?DatabaseManager $database = null,
    ) {}

    public function head(Request $request, string $uploadToken): Response
    {
        $db = $this->database?->connection('pgsql');
        IdleTxGuard::assertZeroTransactions($db);
        EnforceAppSeat::assertAuthorized($request);
        [$scope] = EnsureScopeContext::resolve($request);
        if ($scope->scopeId === null) {
            throw DocumentVaultProblems::fromCode('scope_required', 403);
        }

        $session = $this->sessions->findByToken($scope->accountId, $scope->scopeId, $uploadToken);
        if ($session === null) {
            throw DocumentVaultProblems::fromCode('upload_session_not_found', 404);
        }

        return new Response('', 200, self::TUS_HEADERS + [
            'Upload-Offset' => (string) ($session['received_bytes'] ?? 0),
            'Upload-Length' => (string) ($session['byte_size'] ?? 0),
        ]);
    }

    /**
     * @param Closure(string, bool): ?string $clamAvTransport Incremental ClamAV `zINSTREAM\0` transport
     * @param Closure(string, Closure(): ?string, array<string, string>): array<string, mixed> $s3ConditionalWriter Pull-based S3 writer (`If-None-Match: "*"`)
     * @param ?Closure(string): string $dekWrapper Optional KMS/KEK wrapper for generated 256-bit DEK
     */
    public function patch(
        Request $request,
        string $uploadToken,
        Closure $clamAvTransport,
        Closure $s3ConditionalWriter,
        ?Closure $dekWrapper = null,
    ): Response {
        $db = $this->database?->connection('pgsql');
        IdleTxGuard::assertZeroTransactions($db);
        EnforceAppSeat::assertAuthorized($request);
        [$scope] = EnsureScopeContext::resolve($request);

        if ($scope->scopeId === null) {
            throw DocumentVaultProblems::fromCode('scope_required', 403);
        }

        if ($request->headers->get('Content-Type') !== 'application/offset+octet-stream') {
            throw DocumentVaultProblems::fromCode('invalid_upload_content_type', 415);
        }

        $offsetHeader = $request->headers->get('Upload-Offset');
        if (! is_string($offsetHeader) || preg_match('/\A[0-9]{1,12}\z/', $offsetHeader) !== 1) {
            throw DocumentVaultProblems::fromCode('invalid_upload_header', 422);
        }
        $offset = (int) $offsetHeader;

        $bodyStream = $request->getContent(true);
        if (! is_resource($bodyStream)) {
            throw DocumentVaultProblems::fromCode('invalid_upload_chunk', 422);
        }

        $accountId = $scope->accountId;
        $companyId = $scope->scopeId;

        try {
            $session = $this->sessions->findByToken($accountId, $companyId, $uploadToken);
            if ($session === null) {
                throw DocumentVaultProblems::fromCode('upload_session_not_found', 404);
            }

            $byteSize = (int) ($session['byte_size'] ?? 0);
            $receivedBytes = (int) ($session['received_bytes'] ?? 0);
            if ($receivedBytes !== $offset) {
                throw DocumentVaultProblems::fromCode('upload_offset_conflict', 409);
            }

            $remainingBytes = $byteSize - $offset;
            if ($remainingBytes <= 0) {
                throw DocumentVaultProblems::fromCode('payload_too_large', 413, detail: 'Upload session has already reached declared byte_size.');
            }

            $contentLength = $request->headers->get('Content-Length');
            if (is_string($contentLength) && preg_match('/\A[0-9]{1,12}\z/', $contentLength) === 1) {
                if ((int) $contentLength > $remainingBytes) {
                    throw DocumentVaultProblems::fromCode('payload_too_large', 413, detail: 'Declared Content-Length exceeds upload session byte_size.');
                }
            }

            $initialHash = null;
            if ($offset > 0) {
                $encodedState = $session['hash_state'] ?? null;
                if (! is_string($encodedState) || $encodedState === '') {
                    throw DocumentVaultProblems::fromCode('invalid_upload_chunk', 422, detail: 'Missing incremental hash state for resumed TUS PATCH.');
                }
                $decoded = base64_decode($encodedState, true);
                $restored = $decoded !== false ? @unserialize($decoded, ['allowed_classes' => [HashContext::class]]) : false;
                if (! $restored instanceof HashContext) {
                    throw DocumentVaultProblems::fromCode('invalid_upload_chunk', 422, detail: 'Corrupt incremental hash state for resumed TUS PATCH.');
                }
                $initialHash = $restored;
            }

            IdleTxGuard::assertZeroTransactions($db);

            $uploadId = (string) $session['upload_id'];
            $expectedSha256 = isset($session['expected_sha256']) && is_string($session['expected_sha256'])
                ? $session['expected_sha256']
                : null;
            $identity = sprintf('%s:%s:%s', $accountId, $companyId, $uploadId);
            $partStorageKey = (string) ($session['storage_key'] ?? sprintf('blobs/%s/part-%d.enc', $uploadId, $offset));

            $result = $this->cipher->streamSinglePass4MiB(
                sourceStream: $bodyStream,
                identity: $identity,
                storageKey: $partStorageKey,
                clamAvTransport: $clamAvTransport,
                s3ConditionalWriter: $s3ConditionalWriter,
                beforeChunkIo: static fn () => IdleTxGuard::assertZeroTransactions($db),
                expectedSha256: $expectedSha256,
                dekWrapper: $dekWrapper,
                maxChunkBytes: $remainingBytes,
                totalExpectedBytes: $byteSize,
                baseOffset: $offset,
                initialHashContext: $initialHash,
                extraS3Headers: ['X-Tus-Offset' => (string) $offset],
            );

            $nextOffset = $offset + $result['plaintext_bytes'];
            if ($nextOffset > $byteSize) {
                throw DocumentVaultProblems::fromCode('payload_too_large', 413, detail: 'Uploaded bytes exceed declared upload session byte_size.');
            }

            $this->sessions->advanceOffset(
                accountId: $accountId,
                companyId: $companyId,
                uploadId: $uploadId,
                expectedOffset: $offset,
                nextOffset: $nextOffset,
                hashState: $result['hash_state'],
            );

            if ($nextOffset === $byteSize && $result['sha256_plain'] !== null) {
                $blobId = (string) ($session['blob_id'] ?? $uploadId);
                $finalStorageKey = (string) ($session['storage_key'] ?? ('blobs/'.$result['sha256_plain'].'.enc'));

                $_ = $this->sessions->markScanCompleted(
                    accountId: $accountId,
                    companyId: $companyId,
                    uploadId: $uploadId,
                    scanStatus: 'clean',
                    sha256Plain: $result['sha256_plain'],
                    blobId: $blobId,
                    storageKey: $finalStorageKey,
                    dekWrappedB64: $result['dek_wrapped'],
                );
            }

            return new Response('', 204, self::TUS_HEADERS + [
                'Upload-Offset' => (string) $nextOffset,
            ]);
        } finally {
            fclose($bodyStream);
        }
    }
}
