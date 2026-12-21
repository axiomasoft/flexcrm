<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Presentation\Streaming;

use FlexCrm\Modules\Collab\Application\Actions\ExportSceneAction;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final readonly class DownloadSceneExportController
{
    public function __construct(
        private ExportSceneAction $export,
        private DatabaseManager $db,
    ) {}

    public function __invoke(Request $request, string $id): Response
    {
        if (!Uuid::isValid($id)) {
            return new JsonResponse(['code' => 'invalid_node_id'], 422);
        }

        $format = (string) $request->query('format', ExportSceneAction::FORMAT_SVG);
        $revisionId = $request->query('revisionId');
        if ($revisionId !== null && (!is_string($revisionId) || !Uuid::isValid($revisionId))) {
            return new JsonResponse(['code' => 'invalid_revision_id'], 422);
        }

        [$scope] = RequireFilesScope::resolve($request);
        $companyId = $scope->scopeId;
        if (!is_string($companyId) || !Uuid::isValid($companyId)) {
            return new JsonResponse(['code' => 'files_scope_required'], 403);
        }

        try {
            $connection = $this->db->connection('pgsql');
            $result = $connection->transaction(function () use ($connection, $companyId, $id, $revisionId, $format): ?array {
                $connection->selectOne(
                    "SELECT pg_catalog.set_config('flexcrm.company_id', ?, true), pg_catalog.set_config('vaulter.tenant_id', ?, true)",
                    [$companyId, $companyId],
                    false,
                );

                return $this->export->execute($connection, $companyId, strtolower($id), $revisionId !== null ? strtolower($revisionId) : null, $format);
            });
        } catch (InvalidArgumentException $error) {
            return new JsonResponse(['code' => 'invalid_export_request', 'detail' => $error->getMessage()], 422);
        } catch (RuntimeException $error) {
            return new JsonResponse(['code' => 'export_too_large', 'detail' => $error->getMessage()], 413);
        }

        if ($result === null) {
            return new JsonResponse(['code' => 'scene_not_found'], 404);
        }

        $svg = $result['svg'];

        return new StreamedResponse(
            static function () use ($svg): void {
                echo $svg;
            },
            200,
            [
                'Content-Type' => $result['contentType'],
                'Content-Length' => (string) $result['bytes'],
                'Content-Security-Policy' => "sandbox; default-src 'none'",
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'no-store',
                'X-Scene-Revision-Id' => $result['revisionId'],
            ],
        );
    }
}
