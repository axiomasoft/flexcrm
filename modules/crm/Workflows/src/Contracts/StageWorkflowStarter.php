<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Contracts;

use stdClass;

interface StageWorkflowStarter
{
    /** @return array{0: stdClass, 1: ?string} */
    public function loadPublishedAndDepartment(object $db, object $auth, string $definition): array;

    /** @return array{0: string, 1: array, 2: ?string} */
    public function prepareApprovers(object $auth, stdClass $version, ?string $department): array;

    public function start(object $db, object $auth, string $definition, array $prepared, stdClass $record): ?string;
}
