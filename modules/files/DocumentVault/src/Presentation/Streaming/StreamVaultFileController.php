<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Streaming;

use FlexCrm\Modules\DocumentVault\Application\Stream\Services\StreamGrant;
use FlexCrm\Modules\DocumentVault\Contracts\BlobReader;
use FlexCrm\Modules\DocumentVault\Contracts\DownloadRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\EncryptedStreamResponse;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

final readonly class StreamVaultFileController
{
    public function __construct(
        private StreamGrant $grants,
        private DownloadRepository $downloads,
        private BlobReader $blobs,
        private ?DatabaseManager $database = null,
    ) {}

    public function read(Request $request, string $grant): Response
    {
        if ($this->database !== null && $this->database->connection('pgsql')->transactionLevel() !== 0) {
            throw new ServiceUnavailableHttpException(null, 'ZeroTxStream requires DB::transactionLevel() === 0.');
        }

        [$scope, $actor] = RequireFilesScope::resolve($request);
        $vaultScope = new FilesScope($scope);
        try {
            [$node, $revision] = $this->grants->verify($vaultScope, $grant, time());
        } catch (Throwable) {
            throw new NotFoundHttpException();
        }
        $blob = $this->downloads->authorize($vaultScope, $actor, $node, $revision)['blob'];
        if ($blob->wrappedKey === null || $blob->keyId === null) {
            throw new NotFoundHttpException();
        }

        return EncryptedStreamResponse::make(
            $request->headers->get('Range'),
            $blob->size,
            fn () => $this->blobs->open($blob),
            $request->isMethod('HEAD'),
        );
    }
}
