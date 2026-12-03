<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Presentation\Http\Controllers;

use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Tasks\Application\Dependency\Services\TaskDependencyService;
use FlexCrm\Modules\Tasks\Application\Recurrence\Services\RecurrenceRuleService;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\Template\Services\TaskTemplateService;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexChassis\Wire\WireError;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final readonly class ListTaskConfigurationController
{
    public function __construct(private AccessPipeline $access) {}

    public function templates(Request $request, TaskTemplateService $templates): JsonResponse
    {
        return $this->page($request, 'tsk_templates', TaskTemplateService::PERMISSION, TaskAccess::FEATURE, $templates->read(...));
    }

    public function recurrence(Request $request, RecurrenceRuleService $rules): JsonResponse
    {
        return $this->page($request, 'tsk_recurrence_rules', 'tsk.task.view', TaskDependencyService::FEATURE, $rules->read(...));
    }

    private function page(Request $request, string $table, string $permission, string $feature, callable $read): JsonResponse
    {
        $after = $request->query('after');
        if ($after !== null && !Str::isUuid($after)) {
            throw new WireError('validation_failed', 422, 'Invalid task input.');
        }
        $grant = $this->access->prepare($permission, [], feature: $feature, collection: true);
        $ids = $this->access->execute($grant, static fn (Connection $db): array => $db->table('tasks.'.$table)
            ->useWritePdo()->where('company_id', $grant->companyId)
            ->when($after !== null, static fn ($query) => $query->where('id', '>', $after))
            ->orderBy('id')->limit(100)->pluck('id')->all());
        $items = [];
        foreach ($ids as $id) {
            try {
                $items[] = $read($id);
            } catch (WireError|TaskRuleViolation $error) {
                if ($error->status !== 403 && $error->status !== 404) {
                    throw $error;
                }
            }
        }

        return new JsonResponse(['data' => $items], 200, ['Cache-Control' => 'no-store']);
    }
}
