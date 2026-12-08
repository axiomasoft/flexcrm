<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Presentation\Http\Controllers;

use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskTemplateInput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Application\Template\Services\TaskTemplateService;
use FlexCrm\Modules\Tasks\Domain\Template\TaskTemplateTree;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class CreateTaskTemplateController
{
    public function __construct(private TaskTemplateService $templates) {}

    /** @return array{id: string} */
    #[\NoDiscard]
    public function execute(CreateTaskTemplateInput $input, OperationContext $context): array
    {
        if ($input->title === '' || mb_strlen($input->title) > 255 || $input->nodes === [] || count($input->nodes) > 100
            || ! array_is_list($input->nodes) || ! array_all($input->nodes, static fn (mixed $node): bool => is_array($node))) {
            throw PlanningInputMapper::invalid();
        }

        return ['id' => $this->templates->create($input->title, new TaskTemplateTree($input->nodes))];
    }
}
