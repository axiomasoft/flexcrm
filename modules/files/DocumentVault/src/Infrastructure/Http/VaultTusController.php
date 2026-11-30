<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Http;

use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\AppendTusPartAction;
use FlexCrm\Modules\DocumentVault\Contracts\TusPartRepository;
use FlexCrm\Modules\DocumentVault\Contracts\TusUploadOptions;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class VaultTusController
{
    private const HEADERS = ['Tus-Resumable' => '1.0.0', 'Cache-Control' => 'private, no-store'];

    public function __construct(private TusPartRepository $sessions, private AppendTusPartAction $append) {}

    public function start(Request $request): Response
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $length = $this->integerHeader($request, 'Upload-Length');
        if ($length > 5_368_709_120) {
            throw new UploadRefusal('file_size_exceeded', 413);
        }
        $input = $request->validate([
            'drive_id' => ['required', 'uuid'],
            'parent_id' => ['nullable', 'uuid'],
            'node_id' => ['nullable', 'uuid'],
            'name' => ['nullable', 'string', 'max:255'],
            'mime_type' => ['nullable', 'string', 'max:191'],
            'sha256' => ['nullable', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $upload = $this->sessions->start(new FilesScope($scope), $actor, $input['drive_id'], new TusUploadOptions(
            length: $length,
            parent: $input['parent_id'] ?? null,
            node: $input['node_id'] ?? null,
            name: $input['name'] ?? null,
            mime: $input['mime_type'] ?? null,
            sha256: $input['sha256'] ?? null,
        ));

        return new Response('', 201, self::HEADERS + ['Location' => '/api/v1/files/uploads/tus/'.$upload, 'Upload-Offset' => '0']);
    }

    public function head(Request $request, string $upload): Response
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $status = $this->sessions->status(new FilesScope($scope), $actor, $upload);

        return new Response('', 200, self::HEADERS + ['Upload-Offset' => (string) $status['offset'], 'Upload-Length' => (string) $status['length']]);
    }

    public function patch(Request $request, string $upload): Response
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        if ($request->headers->get('Content-Type') !== 'application/offset+octet-stream') {
            throw new UploadRefusal('invalid_upload_content_type', 415);
        }
        $offset = $this->integerHeader($request, 'Upload-Offset');
        $stream = $request->getContent(true);
        if (!is_resource($stream)) {
            throw new UploadRefusal('invalid_upload_chunk', 422);
        }
        try {
            $next = $this->append->execute(new FilesScope($scope), $actor, $upload, $offset, $stream);
        } finally {
            fclose($stream);
        }

        return new Response('', 204, self::HEADERS + ['Upload-Offset' => (string) $next]);
    }

    private function integerHeader(Request $request, string $header): int
    {
        $number = $request->headers->get($header);
        if (!is_string($number) || preg_match('/\A[0-9]{1,10}\z/', $number) !== 1) {
            throw new UploadRefusal('invalid_upload_header', 422);
        }

        return (int) $number;
    }
}
