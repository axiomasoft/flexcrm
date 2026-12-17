<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Controllers;

use Closure;
use DateTimeImmutable;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Organization\Infrastructure\Identity\InvitationDeliverySimulator;
use FlexCrm\Modules\Organization\Application\InvitationService;
use FlexCrm\Modules\Organization\Application\Ports\CustodyEffectStore;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutbox;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\MemberAuthority;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use FlexCrm\Modules\Organization\Domain\OrgDomainEvent;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Application\Ports\OrgInvitationRepository;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\ControlPlaneClaims;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgCommand;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgHttpContext;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgLocalPolicy;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRead;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRequest;
use FlexCrm\Modules\Organization\Presentation\Http\Support\EtagPreconditionGuard;
use FlexCrm\Modules\Organization\Presentation\Http\Support\OpaqueCursorCodec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class InvitationController
{
    private const string ABILITY = 'org.member.invite';

    public function __construct(
        private OrgHttpContext $context,
        private InvitationDeliverySimulator $delivery,
        private OrgCommand $commands,
        private ControlPlaneClaims $claims,
        private OrgRead $read,
        private InvitationService $invitations,
        private OrgInvitationRepository $repository,
        private OrgTransaction $transactions,
        private OrgLocalPolicy $policy,
        private MemberAuthority $authority,
        private CustodyEffectStore $effects,
        private OpaqueCursorCodec $cursors,
        private EtagPreconditionGuard $etags,
        private OrgOutbox $outbox,
        private UuidGenerator $uuids,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->context->actor($request, self::ABILITY);
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $query = $request->query->all();
        $status = $query['status'] ?? null;
        if (!in_array($status, [null, 'pending', 'accepted', 'expired', 'revoked'], true)
            || array_diff(array_keys($query), ['status', 'department_id', 'cursor', 'limit']) !== []) {
            throw OrganizationProblems::validationFailed();
        }
        $department = isset($query['department_id']) ? OrgRequest::id($query['department_id']) : null;
        $limit = OrgRequest::limit($request);
        $scope = OrgRead::cursorScope($request, $actor, 'invitations:'.$status.':'.$department.':'.$proof->roleRevision());
        $cursor = $this->cursors->decode($query['cursor'] ?? null, $scope);
        $project = $this->authority->prepare($proof, self::ABILITY);
        $page = $this->transactions->run(function () use ($project, $actor, $status, $department, $cursor, $limit, $scope): array {
            $project();
            $rows = $this->repository->page($actor->companyId, $status, $department, $cursor, $limit);
            $page = $this->cursors->page($rows, $limit, $scope, $cursor, static fn (array $row): array => [$row['created_at'], $row['id']]);
            foreach ($page['data'] as &$row) {
                unset($row['created_at']);
                $row = (object) $project($row + ['etag' => $this->tag($row)]);
            }

            return $page;
        });

        return new JsonResponse($page, headers: ['Cache-Control' => 'no-store']);
    }

    public function roleOptions(Request $request): JsonResponse
    {
        $this->context->actor($request, self::ABILITY);
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $options = $this->authority->prepareRoleOptions($proof);

        return new JsonResponse(['data' => $this->transactions->run($options)], headers: ['Cache-Control' => 'no-store']);
    }

    public function store(Request $request): Response
    {
        $actor = $this->context->actor($request, self::ABILITY);
        $input = OrgRequest::input($request, [
            'delivery_email' => 'required|string|email:rfc|max:254', 'target_role_id' => ['required', OrgRequest::UUID],
            'department_id' => ['sometimes', 'nullable', OrgRequest::UUID], 'expires_in_seconds' => 'sometimes|required|integer|between:1,604800',
        ]) + ['expires_in_seconds' => 86400];
        $input['expires_in_seconds'] = (int) $input['expires_in_seconds'];
        $input['delivery_email'] = mb_strtolower(trim($input['delivery_email']));
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $claims = $this->claims->capture($request);
        $project = $this->authority->prepare($proof, self::ABILITY, $input);
        $key = OrgRequest::key($request);
        $pin = $address = $token = null;
        $reserve = fn (): array => $this->repository->reserveAddress(
            $actor->accountId, $actor->companyId, $input['delivery_email'], $this->policy->limit($actor->accountId, 'org.seats.max'),
            ['actor' => $actor->actorId, 'key' => $key, 'input' => $input],
        );

        $response = $this->commands->remote(
            $request, $actor,
            function (string $operation) use ($claims, $input, &$address, &$pin): array {
                try {
                    return $this->invitations->issue($claims, $operation, $input);
                } catch (WireError $error) {
                    // Unknown results, contention and idempotency conflicts retain the original reservation.
                    if (!$error->retryable && $error->status < 500 && !in_array($error->status, [408, 409, 429], true)) {
                        $this->transactions->run(function () use ($address, $pin, $error): void {
                            $this->repository->settleAddress($address, null, $error->errorCode);
                            if (!$this->effects->finalizeCas($pin['id'], $pin['scope_id'], 'pending', $pin['operation_id'],
                                'failed', remoteStatus: $error->status, error: $error->errorCode)) {
                                throw OrganizationProblems::concurrencyConflict();
                            }
                        });
                    }
                    throw OrganizationProblems::fromCode(str_replace('.', '_', $error->errorCode), $error->status, $error->retryable);
                }
            },
            function (array $receipt, string $operation) use ($claims, $input, $project, $reserve, &$address, &$pin, &$token): array {
                $project();
                if ($reserve() !== $address) {
                    throw OrganizationProblems::fromCode('invitation_generation_changed', 409);
                }
                $result = $this->invitations->store($claims, $input, $receipt);
                $token = $receipt['invitation_token'] ?? null;
                $this->repository->startDelivery($claims['company_id'], $result['id'], $operation,
                    hash('sha256', $claims['account_id'].':'.$claims['company_id'].':'.$result['id']));
                $this->repository->settleAddress($address, $result['id']);
                if (!$this->effects->finalizeCas($pin['id'], $claims['company_id'], 'pending', $pin['operation_id'], 'completed')) {
                    throw OrganizationProblems::concurrencyConflict();
                }

                return ['status' => 201, 'body' => $project($result + ['operationId' => $operation])];
            },
            function () use ($input, $actor, $project, $key, $reserve, &$address, &$pin): void {
                $project();
                if (isset($input['department_id']) && $this->read->one('departments', $input['department_id'])['company_id'] !== $actor->companyId) {
                    throw OrganizationProblems::fromCode('resource_not_found', 404);
                }
                $this->authority->assertAssignable($actor->companyId, $input['target_role_id']);
                $address = $reserve();
                // A lost Wire response may span a removal. Never bind a retry of the original K
                // to the generation visible on a later attempt.
                $pin = $this->effects->prepareOperation($actor->accountId, $actor->companyId, 'org.invitation.pin',
                    hash('sha256', $actor->actorId.':'.$key), $address);
            },
        );
        return $this->dispatch($response, $actor->companyId, $project, $token);
    }

    public function resend(Request $request, string $id): Response
    {
        $actor = $this->context->actor($request, self::ABILITY);
        $id = OrgRequest::id($id);
        OrgRequest::input($request, []);
        $project = $this->authority->prepare($request->attributes->get(AccessProof::REQUEST_ATTRIBUTE), self::ABILITY, []);
        $response = $this->commands->local($request, $actor, function (string $operation) use ($actor, $id, $request, $project): array {
            if (!$this->transactions->acquireAdvisoryXactLock('org:invitation:'.$id)) {
                throw OrganizationProblems::concurrencyConflict();
            }
            $row = $this->repository->lockPending($actor->companyId, $id);
            $this->etags->assertMatch($request->header('If-Match'), $this->tag($row));
            if (!$row['delivery_handle'] || !in_array($row['delivery_status'], ['failed', 'sent'], true)) {
                throw OrganizationProblems::fromCode('invitation_reissue_required', 409);
            }
            $this->repository->startDelivery($actor->companyId, $id, $operation, $row['delivery_handle']);

            return ['status' => 200, 'body' => $project(['id' => $id, 'company_id' => $actor->companyId,
                'status' => 'pending', 'operationId' => $operation, 'delivery_status' => 'unconfirmed'])];
        }, authorize: $project);

        return $this->dispatch($response, $actor->companyId, $project, null);
    }

    /** The durable attempt was committed with the command. Do not retain the transient Wire token. */
    private function dispatch(Response $response, string $company, Closure $project, #[\SensitiveParameter] ?string $token): Response
    {
        if (!$response instanceof JsonResponse) {
            return $response;
        }
        $body = (array) $response->getData(true);
        $id = $body['id'] ?? null;
        $operation = $body['operationId'] ?? null;
        $current = $this->transactions->run(function () use ($project, $company, $id, $operation): ?array {
            $project();

            return $id && $operation ? $this->repository->delivery($company, $id, $operation) : null;
        });
        if ($current !== null) {
            $status = $current['delivery_status'];
            if ($status === 'unconfirmed') {
                $status = $this->delivery->deliver($current, $operation, $token);
                if ($status !== 'unconfirmed' && !$this->transactions->run(
                    fn () => $this->repository->finishDelivery($company, $id, $operation, $status),
                )) {
                    $status = 'unconfirmed';
                }
            }
            $body['delivery_status'] = $status;
        }
        $response->setData((object) $this->transactions->run(fn () => $project($body)));

        return $response;
    }

    public function destroy(Request $request, string $id): Response
    {
        $actor = $this->context->actor($request, self::ABILITY);
        $input = OrgRequest::input($request, ['reason' => 'sometimes|string|max:200']);
        $id = OrgRequest::id($id);
        $project = $this->authority->prepare($request->attributes->get(AccessProof::REQUEST_ATTRIBUTE), self::ABILITY, $input);

        return $this->commands->local($request, $actor, function () use ($actor, $id, $request): array {
            if (!$this->transactions->acquireAdvisoryXactLock('org:invitation:'.$id)) {
                throw OrganizationProblems::concurrencyConflict();
            }
            $row = $this->repository->lockPending($actor->companyId, $id);
            $this->etags->assertMatch($request->header('If-Match'), $this->tag($row));
            $this->repository->transition($actor->companyId, $id, null);
            $this->outbox->publish($actor, new OrgDomainEvent($this->uuids->nextUuidV7(), 'org.invitation.revoked',
                new DateTimeImmutable(), 'org:invitation:'.$id, ['company_id' => $actor->companyId, 'invitation_id' => $id]),
                1, 1, $actor->companyId, ['events_audit']);

            return ['status' => 204];
        }, authorize: $project);
    }

    private function tag(array $row): string
    {
        return $this->etags->tag(1, array_intersect_key($row, array_flip(['id', 'company_id', 'status', 'expires_at'])));
    }
}
