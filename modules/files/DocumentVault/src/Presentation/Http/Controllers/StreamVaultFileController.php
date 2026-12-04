<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use App\Http\Streaming\NodeStreamDownloadController;
use Closure;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnforceAppSeat;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnsureScopeContext;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Presentation HTTP controller for `GET /api/v1/files/nodes/{nodeId}/download` (`S04`).
 */
final readonly class StreamVaultFileController
{
    public function __construct(
        private NodeRepository $nodes,
        private DriveRepository $drives,
        private NodeStreamDownloadController $downloader,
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

        if ($contextOverride === null) {
            EnsureScopeContext::resolve($request);
        }

        return $this->downloader->download(
            request: $request,
            nodeId: $nodeId,
            loadMeta: function (string $id, OperationContext $ctx) use ($dekUnwrapper): array {
                $companyId = $ctx->activeCompanyId?->value ?? '';
                $node = $this->nodes->findById($ctx->accountId->value, $companyId, $id);
                if ($node === null) {
                    throw DocumentVaultProblems::fromCode('node_not_found', 404);
                }

                $drive = $this->drives->findById($ctx->accountId->value, $companyId, (string) $node['drive_id']);
                if ($drive === null) {
                    throw DocumentVaultProblems::fromCode('drive_not_found', 404);
                }

                $dekWrapped = (string) ($node['dek_wrapped'] ?? '');
                if ($dekWrapped === '') {
                    throw DocumentVaultProblems::fromCode('blob_not_found', 404);
                }

                return [
                    'node' => $node,
                    'drive' => $drive,
                    'identity' => (string) ($node['crypto_identity'] ?? sprintf('%s:%s:%s', $ctx->accountId->value, $companyId, $id)),
                    'dek' => $dekUnwrapper($dekWrapped),
                    'storage_key' => (string) ($node['storage_key'] ?? ''),
                    'mime_type' => (string) ($node['mime_type'] ?? 'application/octet-stream'),
                    'name' => (string) ($node['name'] ?? 'file.bin'),
                ];
            },
            s3Reader: $s3Reader,
            contextOverride: $contextOverride,
        );
    }
}
