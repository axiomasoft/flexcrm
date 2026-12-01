<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Data\Snapshots\DriveSnapshot;
use Vaulter\Drive\Vaulter;
use Vaulter\Http\Resources\PageResponse;

final readonly class FilesDriveIndexController
{
    public function __construct(private Vaulter $vault) {}

    public function __invoke(Request $request): JsonResponse
    {
        [, $actor] = RequireFilesScope::resolve($request);
        $options = new ListOptions(perPage: PageResponse::perPage($request), cursor: PageResponse::cursor($request));
        $page = $this->vault->drives($actor, $options);

        return PageResponse::make($page, static fn (DriveSnapshot $drive): array => [
            'id' => $drive->id,
            'name' => $drive->name,
            'profile' => $drive->profile,
            'status' => $drive->status->value,
        ], $options->perPage);
    }
}
