<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Workspace;

use Illuminate\Http\JsonResponse;

/** Bound to a single drive after the workspace has authorized a node or its parent. */
interface DriveOffice
{
    public function create(string $kind, string $parent, ?string $name): string;

    public function rename(string $id, string $name, int $sequence): void;

    public function session(string $node): array;

    public function comments(string $node, string $action, array $input): array;

    public function hub(string $operation): JsonResponse;
}
