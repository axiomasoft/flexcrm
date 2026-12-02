<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Http\Erasure;

use Closure;
use FlexCrm\Modules\Audit\Application\Erasure\ErasureRequest;
use FlexCrm\Modules\Audit\Application\Erasure\Ports\ErasureJobs;
use FlexCrm\Modules\Audit\Application\Erasure\Services\SubjectErasureOrchestrator;
use FlexCrm\Modules\Audit\Domain\{AuditAccess, AuditProblem};
use FlexCrm\Modules\Audit\Presentation\Http\AuditPrincipal;
use Illuminate\Http\{JsonResponse, Request};

final readonly class ErasureController
{
    /** @param Closure(string): string $canonicalize */
    public function __construct(
        private ErasureJobs $jobs,
        private SubjectErasureOrchestrator $orchestrator,
        private Closure $canonicalize,
        private ?AuditPrincipal $auditPrincipal = null,
    ) {}

    public function submit(Request $request): JsonResponse
    {
        $scope = $this->principal($request)->scope;
        if (strlen($request->getContent()) > 4096) {
            throw new AuditProblem(413, 'erasure_request_too_large');
        }
        try {
            $canonical = ($this->canonicalize)($request->getContent());
            $input = json_decode($canonical, flags: JSON_THROW_ON_ERROR);
        } catch (\InvalidArgumentException | \JsonException) {
            throw new AuditProblem(422, 'invalid_erasure_request');
        }
        $keys = $request->headers->all('Idempotency-Key');
        $command = ErasureRequest::from(count($keys) === 1 ? $keys[0] : '', (array) $input);
        $job = $this->jobs->submit($scope, $command);
        if ($job['phase'] === 1) {
            $job = $this->orchestrator->advance($scope, $job['id']);
            if ($job['status'] === 'preflight_failed') {
                throw new AuditProblem(503, 'preflight_failed');
            }
        }

        return new JsonResponse($this->publicJob($job), 202, ['Cache-Control' => 'no-store']);
    }

    public function job(Request $request, string $id): JsonResponse
    {
        return new JsonResponse($this->publicJob($this->jobs->job($this->principal($request)->scope, $id)),
            headers: ['Cache-Control' => 'no-store']);
    }

    public function receipt(Request $request, string $id): JsonResponse
    {
        return new JsonResponse($this->jobs->receipt($this->principal($request)->scope, $id),
            headers: ['Cache-Control' => 'no-store']);
    }

    private function principal(Request $request): AuditAccess
    {
        try {
            $access = $this->auditPrincipal !== null
                ? $this->auditPrincipal->resolve($request)
                : $request->attributes->get(AuditAccess::class);
        } catch (AuditProblem) {
            throw new AuditProblem(403, 'erasure_access_denied');
        }
        if (!$access instanceof AuditAccess || !in_array('compliance.erasure.manage', $access->capabilities, true)) {
            throw new AuditProblem(403, 'erasure_access_denied');
        }

        return $access;
    }

    private function publicJob(array $job): array
    {
        return array_intersect_key($job, array_flip(['id', 'status', 'phase', 'spaces_checked', 'receipt_id']));
    }
}
