<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use App\Http\Streaming\ZeroTxStream;
use Closure;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\UploadSessionRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnforceAppSeat;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnsureScopeContext;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * TUS `1.0.0` `HEAD`/`PATCH` Data-Plane controller backed by {@see ZeroTxStream} and `IdleTxGuard` (`S04`).
 */
final readonly class HandleTusUploadController
{
    private const array TUS_HEADERS = [
        'Tus-Resumable' => '1.0.0',
        'Cache-Control' => 'private, no-store',
    ];

    public function __construct(
        private UploadSessionRepository $sessions,
        private ZeroTxStream $stream,
        private ?DatabaseManager $database = null,
    ) {}

    public function head(Request $request, string $uploadToken): Response
    {
        $db = $this->database?->connection('pgsql');
        IdleTxGuard::assertZeroTransactions($db);
        EnforceAppSeat::assertAuthorized($request);
        [$scope] = EnsureScopeContext::resolve($request);

        $session = $this->sessions->findByToken($scope->accountId, (string) $scope->scopeId, $uploadToken);
        if ($session === null) {
            throw DocumentVaultProblems::fromCode('upload_session_not_found', 404);
        }

        return new Response('', 200, self::TUS_HEADERS + [
            'Upload-Offset' => (string) ($session['received_bytes'] ?? 0),
            'Upload-Length' => (string) ($session['byte_size'] ?? 0),
        ]);
    }

    /**
     * @param Closure(string): string $clamAvTransport
     * @param Closure(string, resource|string, array<string, string>): array<string, mixed> $s3ConditionalWriter
     */
    public function patch(
        Request $request,
        string $uploadToken,
        Closure $clamAvTransport,
        Closure $s3ConditionalWriter,
    ): Response {
        $db = $this->database?->connection('pgsql');
        IdleTxGuard::assertZeroTransactions($db);
        EnforceAppSeat::assertAuthorized($request);
        [$scope] = EnsureScopeContext::resolve($request);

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
        $companyId = (string) $scope->scopeId;

        try {
            $session = $this->sessions->findByToken($accountId, $companyId, $uploadToken);
            if ($session === null) {
                throw DocumentVaultProblems::fromCode('upload_session_not_found', 404);
            }
            if ((int) ($session['received_bytes'] ?? 0) !== $offset) {
                throw DocumentVaultProblems::fromCode('upload_offset_conflict', 409);
            }

            $uploadId = (string) $session['upload_id'];
            $expectedSha256 = isset($session['expected_sha256']) && is_string($session['expected_sha256'])
                ? $session['expected_sha256']
                : null;
            $identity = sprintf('%s:%s:%s', $accountId, $companyId, $uploadId);

            $result = $this->stream->upload(
                sourceStream: $bodyStream,
                identity: $identity,
                db: $db,
                phaseAReadMeta: fn (): array => $session,
                clamAvTransport: $clamAvTransport,
                s3ConditionalWriter: $s3ConditionalWriter,
                phaseDCommitMeta: function (array $completed) use ($accountId, $companyId, $uploadId, $offset, $session): array {
                    $nextOffset = $offset + (int) $completed['plaintext_bytes'];
                    $this->sessions->advanceOffset($accountId, $companyId, $uploadId, $offset, $nextOffset);
                    $blobId = (string) ($session['blob_id'] ?? $uploadId);
                    $storageKey = (string) ($session['storage_key'] ?? ('blobs/'.$completed['sha256_plain'].'.enc'));

                    $this->sessions->markScanCompleted(
                        accountId: $accountId,
                        companyId: $companyId,
                        uploadId: $uploadId,
                        scanStatus: 'clean',
                        sha256Plain: $completed['sha256_plain'],
                        blobId: $blobId,
                        storageKey: $storageKey,
                        dekWrappedB64: $completed['dek_wrapped'],
                    );

                    return ['next_offset' => $nextOffset] + $completed;
                },
                expectedSha256: $expectedSha256,
            );

            return new Response('', 204, self::TUS_HEADERS + [
                'Upload-Offset' => (string) $result['next_offset'],
            ]);
        } finally {
            fclose($bodyStream);
        }
    }
}
