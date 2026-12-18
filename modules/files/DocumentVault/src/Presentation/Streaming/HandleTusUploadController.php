<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Streaming;

use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\AppendTusPartAction;
use FlexCrm\Modules\DocumentVault\Contracts\TusPartRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\FilesHttpBoundary;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final readonly class HandleTusUploadController
{
    private const array HEADERS = ['Tus-Resumable' => '1.0.0', 'Cache-Control' => 'private, no-store'];

    public function __construct(
        private TusPartRepository $sessions,
        private AppendTusPartAction $append,
        private ?DatabaseManager $database = null,
    ) {}

    public function head(Request $request, string $upload): Response
    {
        try {
            $this->assertIdleTransaction();
            [$scope, $actor] = RequireFilesScope::resolve($request);
            $status = $this->sessions->status(new FilesScope($scope), $actor, $upload);

            return new Response('', 200, self::HEADERS + [
                'Upload-Offset' => (string) $status['offset'],
                'Upload-Length' => (string) $status['length'],
            ]);
        } catch (UploadRefusal $failure) {
            return $this->refusal($request, $failure)->setContent('');
        }
    }

    public function patch(Request $request, string $upload): Response
    {
        try {
            $this->assertIdleTransaction();
            [$scope, $actor] = RequireFilesScope::resolve($request);
            if ($request->headers->get('Content-Type') !== 'application/offset+octet-stream') {
                throw new UploadRefusal('invalid_upload_content_type', 415);
            }
            $offset = self::integerHeader($request, 'Upload-Offset');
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
        } catch (UploadRefusal $failure) {
            return $this->refusal($request, $failure);
        }
    }

    private function refusal(Request $request, UploadRefusal $failure): Response
    {
        $response = FilesHttpBoundary::project($request, DocumentVaultProblems::fromUploadRefusal($failure));
        $response->headers->add(self::HEADERS);

        return $response;
    }

    private function assertIdleTransaction(): void
    {
        if ($this->database !== null && $this->database->connection('pgsql')->transactionLevel() !== 0) {
            throw new ServiceUnavailableHttpException(null, 'TUS Data-Plane requires DB::transactionLevel() === 0.');
        }
    }

    private static function integerHeader(Request $request, string $header): int
    {
        $number = $request->headers->get($header);
        if (!is_string($number) || preg_match('/\A[0-9]{1,10}\z/', $number) !== 1) {
            throw new UploadRefusal('invalid_upload_header', 422);
        }

        return (int) $number;
    }
}
