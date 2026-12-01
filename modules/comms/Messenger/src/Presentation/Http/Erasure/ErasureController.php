<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\Erasure;

use Closure;
use FlexCrm\Modules\Messenger\Application\Erasure\ErasureRequest;
use FlexCrm\Modules\Messenger\Application\Erasure\Ports\ErasureJobs;
use FlexCrm\Modules\Messenger\Application\Erasure\Services\SubjectErasureOrchestrator;
use FlexCrm\Modules\Messenger\Domain\{MessengerAccess, MessengerProblem};
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\{JsonResponse, Request};
use Ramsey\Uuid\Uuid;

final readonly class ErasureController
{
    /** @param Closure(string): string $canonicalize */
    public function __construct(private ErasureJobs $jobs, private Container $container, private Closure $canonicalize) {}

    public function submit(Request $request): JsonResponse
    {
        $scope = $this->principal($request)->scope;
        if (strlen($request->getContent()) > 4096) {
            throw new MessengerProblem(413, 'erasure_request_too_large');
        }
        try {
            $canonical = ($this->canonicalize)($request->getContent());
            $input = json_decode($canonical, flags: JSON_THROW_ON_ERROR);
        } catch (\InvalidArgumentException | \JsonException) {
            throw new MessengerProblem(422, 'invalid_erasure_request');
        }
        $keys = $request->headers->all('Idempotency-Key');
        $command = ErasureRequest::from(count($keys) === 1 ? $keys[0] : '', (array) $input);
        $job = $this->jobs->submit($scope, $command);
        if ($this->container->bound(SubjectErasureOrchestrator::class)) {
            $job = $this->container->make(SubjectErasureOrchestrator::class)->advance($scope, $job['id']);
        } elseif ($job['phase'] === 1) {
            $lease = Uuid::uuid7()->toString();
            if ($this->jobs->claim($scope, $job['id'], $lease) !== null) {
                $this->jobs->checkpoint($scope, $job['id'], $lease, ['status' => 'preflight_failed']);
            }

            throw new MessengerProblem(503, 'preflight_failed');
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

    private function principal(Request $request): MessengerAccess
    {
        $access = $request->attributes->get(MessengerAccess::class);
        if (!$access instanceof MessengerAccess || !in_array('compliance.erasure.manage', $access->capabilities, true)) {
            throw new MessengerProblem(403, 'erasure_access_denied');
        }

        return $access;
    }

    private function publicJob(array $job): array
    {
        return array_intersect_key($job, array_flip(['id', 'status', 'phase', 'spaces_checked']));
    }
}
