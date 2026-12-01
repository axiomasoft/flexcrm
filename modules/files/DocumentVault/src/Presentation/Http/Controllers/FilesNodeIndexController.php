<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Http\Resources\NodeResponses;

final readonly class FilesNodeIndexController
{
    public function __construct(private NodeResponses $responses) {}

    public function __invoke(ListFilesNodesRequest $request, string $kind): JsonResponse
    {
        $options = $request->options(NodeKind::from($kind));
        $parent = $request->validated('parent_id');

        return $this->responses->withinDrive($request, $request->validated('drive_id'),
            fn (DriveHandle $drive): JsonResponse => $this->responses->page(
                $drive, $drive->nodes()->children($parent, $options), $options->perPage,
            ));
    }
}
