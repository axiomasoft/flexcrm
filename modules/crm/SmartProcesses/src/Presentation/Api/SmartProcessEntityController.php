<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Presentation\Api;

use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Actions\ChangeSmartProcessIndexAction;
use FlexCrm\Modules\SmartProcesses\Contracts\SmartProcessRegistry;
use FlexCrm\Modules\SmartProcesses\Domain\Schema\CustomFieldValidator;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblems;
use FlexCrm\Modules\SmartProcesses\Presentation\Api\Requests\SmartProcessRequest;
use FlexCrm\Modules\SmartProcesses\Presentation\Api\Resources\SmartProcessResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class SmartProcessEntityController
{
    public function __construct(private SmartProcessRegistry $registry) {}

    public function index(Request $request): JsonResponse
    {
        $after = $request->query('after');
        if ($after !== null && !CustomFieldValidator::uuid($after)) {
            throw SmartProcessesProblems::fromCode('validation_failed');
        }

        return SmartProcessResource::respond($this->registry->list($after));
    }

    public function store(Request $request): JsonResponse
    {
        return SmartProcessResource::respond($this->registry->create(SmartProcessRequest::body($request)), 201);
    }

    public function show(string $slug): JsonResponse
    {
        return SmartProcessResource::respond($this->registry->get($slug));
    }

    public function update(Request $request, string $slug): JsonResponse
    {
        return SmartProcessResource::respond($this->registry->update($slug, SmartProcessRequest::body($request)));
    }

    public function destroy(string $slug): Response
    {
        $this->registry->archive($slug);

        return new Response(status: 204);
    }

    public function indexField(Request $request, string $slug, string $key, ChangeSmartProcessIndexAction $action): JsonResponse
    {
        $input = SmartProcessRequest::body($request);
        if (!is_bool($input['is_indexed'] ?? null) || array_diff(array_keys($input), ['is_indexed', 'is_unique', 'is_trgm_indexed']) !== []
            || count(array_filter($input, is_bool(...))) !== count($input)) {
            throw SmartProcessesProblems::fromCode('validation_failed');
        }

        return SmartProcessResource::respond($action->execute($slug, $key, $input));
    }
}
