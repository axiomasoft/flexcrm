<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Template\Ports;

use FlexCrm\Modules\Tasks\Domain\Template\TaskTemplateTree;

interface TaskTemplateRepository
{
    /** @return array{id: string, title: string, author_id: string, version: int} */
    public function find(string $company, string $id, bool $lock = false): array;

    public function tree(string $company, string $id): TaskTemplateTree;

    public function create(string $company, string $actor, string $title, TaskTemplateTree $tree): string;

    public function replace(string $company, string $id, string $title, TaskTemplateTree $tree): void;

    public function archive(string $company, string $id): void;

    public function setTaskStart(string $company, string $id, string $startAt): void;
}
