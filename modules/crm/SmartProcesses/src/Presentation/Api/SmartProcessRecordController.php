<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Presentation\Api;

use FlexCrm\Modules\SmartProcesses\Application\Projection\Services\ListSmartProcessRecords;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Services\SmartProcessRecords;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Services\StageTransitioner;
use FlexCrm\Modules\SmartProcesses\Domain\Schema\CustomFieldValidator;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblems;
use FlexCrm\Modules\SmartProcesses\Presentation\Api\Requests\SmartProcessRequest;
use FlexCrm\Modules\SmartProcesses\Presentation\Api\Resources\SmartProcessResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class SmartProcessRecordController
{
    public function __construct(private SmartProcessRecords $records) {}

    public function index(Request $request, string $slug, ListSmartProcessRecords $list): JsonResponse
    {
        $page = $list->execute($slug, ...SmartProcessRequest::listing($request));

        return SmartProcessResource::respond($page['records'], meta: ['cursor' => $page['cursor']]);
    }

    public function store(Request $request, string $slug): JsonResponse
    {
        return SmartProcessResource::respond($this->records->create($slug, SmartProcessRequest::record($request, true)), 201);
    }

    public function show(string $slug, string $id): JsonResponse
    {
        return SmartProcessResource::respond($this->records->get($slug, strtolower($id)));
    }

    public function update(Request $request, string $slug, string $id): JsonResponse
    {
        $input = SmartProcessRequest::record($request, false);
        $version = SmartProcessRequest::version($input);
        unset($input['version']);

        return SmartProcessResource::respond($this->records->update($slug, strtolower($id), $version, $input));
    }

    public function destroy(Request $request, string $slug, string $id): Response
    {
        $input = SmartProcessRequest::body($request);
        if (array_keys($input) !== ['version']) {
            throw SmartProcessesProblems::fromCode('validation_failed');
        }
        $this->records->delete($slug, strtolower($id), SmartProcessRequest::version($input));

        return new Response(status: 204);
    }

    public function move(Request $request, string $slug, string $id, StageTransitioner $transition): JsonResponse
    {
        $input = SmartProcessRequest::body($request);
        if (array_diff(array_keys($input), ['stage_id', 'version']) !== [] || !CustomFieldValidator::uuid($input['stage_id'] ?? null)) {
            throw SmartProcessesProblems::fromCode('validation_failed');
        }

        return SmartProcessResource::respond($transition->move($slug, strtolower($id), $input['stage_id'], SmartProcessRequest::version($input)));
    }
}
