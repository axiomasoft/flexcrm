<?php

declare(strict_types=1);

namespace App\Http\Streaming;

use Closure;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnsureScopeContext;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Data-Plane streaming download controller (`GET /api/v1/files/nodes/{nodeId}/download`, `S04`).
 */
final readonly class NodeStreamDownloadController
{
    public function __construct(
        private ZeroTxStream $stream,
        private FlexCrmDrivePermissionGuard $permissionGuard = new FlexCrmDrivePermissionGuard(),
        private ?DatabaseManager $database = null,
    ) {}

    /**
     * Streams a decrypted node blob while guaranteeing `DB::transactionLevel() === 0` during S3 I/O.
     *
     * @param Closure(string, OperationContext): array{node: array<string, mixed>, drive: array<string, mixed>, identity: string, dek: string, storage_key: string, mime_type: string, name: string} $loadMeta
     * @param Closure(string): resource $s3Reader
     */
    #[\NoDiscard]
    public function download(
        Request $request,
        string $nodeId,
        Closure $loadMeta,
        Closure $s3Reader,
        ?OperationContext $contextOverride = null,
    ): Response {
        $db = $this->database?->connection('pgsql');
        IdleTxGuard::assertZeroTransactions($db);

        $ctx = $contextOverride ?? EnsureScopeContext::toOperationContext($request);
        $referrerEntityType = $request->headers->get('FlexCrm-Referrer-Entity-Type');
        if (is_string($referrerEntityType) && $referrerEntityType === '') {
            $referrerEntityType = null;
        }

        $meta = $loadMeta($nodeId, $ctx);
        $this->permissionGuard->assertPersonalDriveIsolation(
            $meta['drive'],
            $ctx,
            is_string($referrerEntityType) ? $referrerEntityType : null,
        );
        $this->permissionGuard->assertCanReadNode($meta['node'], $ctx, $meta['drive'], 'download');

        IdleTxGuard::assertZeroTransactions($db);

        return new StreamedResponse(
            function () use ($db, $meta, $s3Reader): void {
                $out = fopen('php://output', 'wb');
                if ($out === false) {
                    throw DocumentVaultProblems::fromCode('stream_unavailable', 503, retryable: true);
                }
                try {
                    $_ = $this->stream->download(
                        $db,
                        static fn (): array => [
                            'identity' => $meta['identity'],
                            'dek' => $meta['dek'],
                            'storage_key' => $meta['storage_key'],
                        ],
                        $s3Reader,
                        $out,
                    );
                } finally {
                    fclose($out);
                }
            },
            200,
            [
                'Content-Type' => $meta['mime_type'],
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ],
        );
    }
}
