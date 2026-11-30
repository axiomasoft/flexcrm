<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Http;

use FlexCrm\Modules\DocumentVault\Application\Stream\Services\StreamGrant;
use FlexCrm\Modules\DocumentVault\Contracts\BlobReader;
use FlexCrm\Modules\DocumentVault\Contracts\DownloadRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

final readonly class VaultDownloadController
{
    public function __construct(private StreamGrant $grants, private DownloadRepository $downloads, private BlobReader $blobs) {}

    public function issue(Request $request, string $node): JsonResponse
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $ttl = filter_var($request->query('ttl', '60'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 300]]);
        if ($ttl === false) {
            return new JsonResponse(['code' => 'invalid_stream_grant_ttl'], 422, ['Cache-Control' => 'private, no-store']);
        }
        $vaultScope = new FilesScope($scope);
        $selected = $this->downloads->authorize($vaultScope, $actor, $node, null);
        $grant = $this->grants->issue($vaultScope, $node, $selected['revision'], $ttl, time());

        return new JsonResponse(['stream_grant' => $grant], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function read(Request $request, string $grant): Response
    {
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

        return EncryptedStreamResponse::make($request->headers->get('Range'), $blob->size, fn () => $this->blobs->open($blob), $request->isMethod('HEAD'));
    }
}
