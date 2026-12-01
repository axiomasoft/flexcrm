<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Http\Webhooks;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Webhooks\Ports\WebhookControlStore;
use FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookControl;
use FlexCrm\Modules\Audit\Application\Webhooks\WebhookProblem;
use Illuminate\Http\{JsonResponse, Request};
use Ramsey\Uuid\Uuid;

final readonly class WebhookController
{
    /** @param Closure(Request): ScopeContext $admit */
    public function __construct(private WebhookControlStore $store, private WebhookControl $control, private Closure $admit) {}

    public function subscriptions(Request $request): JsonResponse
    {
        return $this->page($request, false);
    }

    public function deliveries(Request $request): JsonResponse
    {
        return $this->page($request, true);
    }

    public function delivery(Request $request, string $id): JsonResponse
    {
        return $this->respond($request, fn (ScopeContext $scope): array => $this->store->delivery($scope, $id));
    }

    public function create(Request $request): JsonResponse
    {
        return $this->mutation($request, 'create', null, 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->mutation($request, 'update', $id);
    }

    public function delete(Request $request, string $id): JsonResponse
    {
        return $this->mutation($request, 'delete', $id);
    }

    public function rotate(Request $request, string $id): JsonResponse
    {
        return $this->mutation($request, 'rotate', $id);
    }

    public function test(Request $request, string $id): JsonResponse
    {
        return $this->mutation($request, 'test', $id, 202);
    }

    public function replay(Request $request, string $id): JsonResponse
    {
        return $this->mutation($request, 'replay', $id, 202);
    }

    private function page(Request $request, bool $deliveries): JsonResponse
    {
        return $this->respond($request, function (ScopeContext $scope) use ($request, $deliveries): array {
            $cursor = $request->query('after');
            $limit = $request->query('limit', '50');
            if (($cursor !== null && (!is_string($cursor) || !Uuid::isValid($cursor)))
                || !is_string($limit) || preg_match('/\A(?:[1-9][0-9]?|100)\z/', $limit) !== 1) {
                throw new WebhookProblem(422, 'webhook_invalid_pagination');
            }

            return $this->store->page($scope, $deliveries, $cursor, (int) $limit);
        });
    }

    private function mutation(Request $request, string $command, ?string $id, int $status = 200): JsonResponse
    {
        return $this->respond($request, function (ScopeContext $scope) use ($request, $command, $id): array {
            if (strlen($request->getContent()) > 8192) {
                throw new WebhookProblem(413, 'webhook_request_too_large');
            }

            return $this->control->execute($scope, $command, $id,
                $this->uniqueHeader($request, 'Idempotency-Key'), $this->uniqueHeader($request, 'If-Match'), $request->getContent());
        }, $status);
    }

    private function respond(Request $request, Closure $action, int $status = 200): JsonResponse
    {
        try {
            $result = $action(($this->admit)($request));
            $headers = isset($result['revision']) ? ['ETag' => '"'.$result['revision'].'"'] : [];

            return new JsonResponse($result, $status, $headers + ['Cache-Control' => 'no-store']);
        } catch (WebhookProblem $e) {
            return $this->problem($e->status, $e->getMessage());
        } catch (\RuntimeException) {
            return $this->problem(503, 'webhook_authority_unavailable');
        }
    }

    private function problem(int $status, string $code): JsonResponse
    {
        return new JsonResponse(['type' => '/problems/'.$code, 'title' => $code, 'status' => $status, 'code' => $code],
            $status, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store']);
    }

    private function uniqueHeader(Request $request, string $name): ?string
    {
        $values = $request->headers->all($name);

        return count($values) === 1 ? $values[0] : null;
    }
}
