<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Http\Webhooks;

use Closure;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Http\{ProblemProjector, ProblemProjectorConfig};
use FlexCrm\Modules\Audit\Application\Webhooks\Ports\WebhookControlStore;
use FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookControl;
use Illuminate\Http\{JsonResponse, Request};
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

final readonly class WebhookController
{
    /** @param Closure(Request): ScopeContext $admit */
    public function __construct(private WebhookControlStore $store, private WebhookControl $control, private Closure $admit) {}

    public function subscriptions(Request $request): Response
    {
        return $this->page($request, false);
    }

    public function deliveries(Request $request): Response
    {
        return $this->page($request, true);
    }

    public function delivery(Request $request, string $id): Response
    {
        return $this->respond($request, fn (ScopeContext $scope): array => $this->store->delivery($scope, $id));
    }

    public function create(Request $request): Response
    {
        return $this->mutation($request, 'create', null, 201);
    }

    public function update(Request $request, string $id): Response
    {
        return $this->mutation($request, 'update', $id);
    }

    public function delete(Request $request, string $id): Response
    {
        return $this->mutation($request, 'delete', $id);
    }

    public function rotate(Request $request, string $id): Response
    {
        return $this->mutation($request, 'rotate', $id);
    }

    public function test(Request $request, string $id): Response
    {
        return $this->mutation($request, 'test', $id, 202);
    }

    public function replay(Request $request, string $id): Response
    {
        return $this->mutation($request, 'replay', $id, 202);
    }

    private function page(Request $request, bool $deliveries): Response
    {
        return $this->respond($request, function (ScopeContext $scope) use ($request, $deliveries): array {
            $cursor = $request->query('after');
            $limit = $request->query('limit', '50');
            if (($cursor !== null && (!is_string($cursor) || !Uuid::isValid($cursor)))
                || !is_string($limit) || preg_match('/\A(?:[1-9][0-9]?|100)\z/', $limit) !== 1) {
                throw new DomainProblem(ProblemCategory::Validation, 'audit.webhook_invalid_pagination', 'Invalid webhook pagination parameters.');
            }

            return $this->store->page($scope, $deliveries, $cursor, (int) $limit);
        });
    }

    private function mutation(Request $request, string $command, ?string $id, int $status = 200): Response
    {
        return $this->respond($request, function (ScopeContext $scope) use ($request, $command, $id): array {
            if (strlen($request->getContent()) > 8192) {
                throw new DomainProblem(ProblemCategory::Validation, 'audit.webhook_request_too_large', 'Webhook request payload is too large.', httpStatusOverride: 413);
            }

            return $this->control->execute($scope, $command, $id,
                $this->uniqueHeader($request, 'Idempotency-Key'), $this->uniqueHeader($request, 'If-Match'), $request->getContent());
        }, $status);
    }

    private function respond(Request $request, Closure $action, int $status = 200): Response
    {
        try {
            $result = $action(($this->admit)($request));
            $headers = isset($result['revision']) ? ['ETag' => '"'.$result['revision'].'"'] : [];

            return new JsonResponse($result, $status, $headers + ['Cache-Control' => 'no-store']);
        } catch (DomainProblem $e) {
            return $this->project($e, $request);
        } catch (\RuntimeException) {
            return $this->project(new DomainProblem(ProblemCategory::Unavailable, 'audit.webhook_authority_unavailable', 'Webhook authority unavailable.'), $request);
        }
    }

    private function project(DomainProblem $problem, Request $request): Response
    {
        $projector = new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:'));
        $traceId = (string) ($request->headers->get('traceparent') ?: Uuid::uuid7()->toString());

        return $projector->toRestResponse($problem, $traceId, $request->getPathInfo());
    }

    private function uniqueHeader(Request $request, string $name): ?string
    {
        $values = $request->headers->all($name);

        return count($values) === 1 ? $values[0] : null;
    }
}
