<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\WorkspacePageCursor;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Vaulter\Data\Page;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Data\Snapshots\DriveSnapshot;
use Vaulter\Drive\Vaulter;
use Vaulter\Http\Resources\PageResponse;

final readonly class FilesDriveIndexController
{
    public function __construct(
        private Vaulter $vault,
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private WorkspacePageCursor $cursors,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || !$actor->can(FilesDrivePrincipal::READ)) {
            throw new AccessDeniedHttpException();
        }
        $perPage = PageResponse::perPage($request);
        $token = PageResponse::cursor($request);
        $query = (string) $request->server->get('QUERY_STRING');
        $pairs = $query === '' ? [] : explode('&', $query);
        if (count($pairs) !== count($request->query())
            || array_diff(array_keys($request->query()), ['cursor', 'per_page'])
            || array_any($pairs, static fn (string $pair): bool => !in_array(explode('=', $pair, 2)[0], ['cursor', 'per_page'], true))
            || ($request->query->has('cursor') && ($token === null || !preg_match('/\A[A-Za-z0-9_-]+\z/', $token)))) {
            throw new UnprocessableEntityHttpException();
        }

        $page = $this->transaction->run($this->database->connection('pgsql'), $scope,
            function (Connection $db) use ($actor, $perPage, $token): Page {
                $context = $this->cursors->driveContext($db, $actor, $perPage);
                $cursor = $this->cursors->open($token, $context);
                $actor->assertCurrent($db);
                $result = $this->vault->drives($actor, new ListOptions(perPage: $perPage, cursor: $cursor));
                if ($context !== $this->cursors->driveContext($db, $actor, $perPage)) {
                    throw new AccessDeniedHttpException();
                }
                $actor->assertCurrent($db);

                return new Page($result->items, $this->cursors->seal($result->nextCursor, $context));
            });

        $response = PageResponse::make($page, static fn (DriveSnapshot $drive): array => [
            'id' => $drive->id,
            'name' => $drive->name,
            'profile' => $drive->profile,
            'status' => $drive->status->value,
        ], $perPage);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
