<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use Closure;
use FlexCrm\Modules\DocumentVault\Application\Services\SegmentedSecretStreamCipher;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnforceAppSeat;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnsureScopeContext;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Presentation HTTP controller for `GET /api/v1/files/nodes/{nodeId}/download` (`S04`).
 */
final readonly class StreamVaultFileController
{
    public function __construct(
        private NodeRepository $nodes,
        private DriveRepository $drives,
        private SegmentedSecretStreamCipher $cipher = new SegmentedSecretStreamCipher(),
        private FlexCrmDrivePermissionGuard $permissionGuard = new FlexCrmDrivePermissionGuard(),
        private ?DatabaseManager $database = null,
    ) {}

    /**
     * @param Closure(string): string $dekUnwrapper
     * @param Closure(string): resource $s3Reader
     */
    public function download(
        Request $request,
        string $nodeId,
        Closure $dekUnwrapper,
        Closure $s3Reader,
        ?OperationContext $contextOverride = null,
    ): Response {
        $db = $this->database?->connection('pgsql');
        IdleTxGuard::assertZeroTransactions($db);
        EnforceAppSeat::assertAuthorized($request);

        $ctx = $contextOverride ?? EnsureScopeContext::toOperationContext($request);
        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);

        $node = $this->nodes->findById($ctx->accountId->value, $companyId, $nodeId);
        if ($node === null) {
            throw DocumentVaultProblems::fromCode('node_not_found', 404);
        }

        $drive = $this->drives->findById($ctx->accountId->value, $companyId, (string) $node['drive_id']);
        if ($drive === null) {
            throw DocumentVaultProblems::fromCode('drive_not_found', 404);
        }

        $referrerEntityType = $request->headers->get('FlexCrm-Referrer-Entity-Type');
        if (is_string($referrerEntityType) && $referrerEntityType === '') {
            $referrerEntityType = null;
        }

        $this->permissionGuard->assertPersonalDriveIsolation(
            $drive,
            $ctx,
            is_string($referrerEntityType) ? $referrerEntityType : null,
        );
        $this->permissionGuard->assertCanReadNode($node, $ctx, $drive, 'download');

        $dekWrapped = (string) ($node['dek_wrapped'] ?? '');
        if ($dekWrapped === '') {
            throw DocumentVaultProblems::fromCode('blob_not_found', 404);
        }

        $identity = (string) ($node['crypto_identity'] ?? sprintf('%s:%s:%s', $ctx->accountId->value, $companyId, $nodeId));
        $storageKey = (string) ($node['storage_key'] ?? '');
        $mimeType = (string) ($node['mime_type'] ?? 'application/octet-stream');
        $dek = $dekUnwrapper($dekWrapped);

        IdleTxGuard::assertZeroTransactions($db);

        return new StreamedResponse(
            function () use ($db, $identity, $dek, $storageKey, $s3Reader): void {
                $out = fopen('php://output', 'wb');
                if ($out === false) {
                    sodium_memzero($dek);
                    throw DocumentVaultProblems::fromCode('stream_unavailable', 503, retryable: true);
                }

                $cipherStream = null;
                try {
                    IdleTxGuard::assertZeroTransactions($db);
                    $cipherStream = $s3Reader($storageKey);
                    if (! is_resource($cipherStream)) {
                        throw DocumentVaultProblems::fromCode('blob_not_found', 404);
                    }
                    IdleTxGuard::assertZeroTransactions($db);
                    $_ = $this->cipher->decryptStream($cipherStream, $out, $identity, $dek);
                } finally {
                    sodium_memzero($dek);
                    if (is_resource($cipherStream)) {
                        fclose($cipherStream);
                    }
                    fclose($out);
                }
            },
            200,
            [
                'Content-Type' => $mimeType,
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ],
        );
    }
}
