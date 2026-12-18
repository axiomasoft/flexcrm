<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Presentation\Wire;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\{WireError, WireOperation, WireProtocol, WireRequest, WireResponse, WireResult};
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgAccessAuthorityRepository;
use FlexCrm\Modules\Access\Infrastructure\Wire\CrmWireRoleProof;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskFromSourceInput;
use FlexCrm\Modules\Tasks\Application\Queries\ReadTaskSourceQuery;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\CreateTaskFromSourceRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\WakeupTenantSelection;
use Illuminate\Contracts\Encryption\{DecryptException, Encrypter};
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\Selection;
use Throwable;

final readonly class MessageTaskLinksWireController
{
    public const string PATH = '/internal/v1/tasks/message-links';
    public const string OPERATION = 'tasks.messages.task_links';

    public function __construct(
        private WireProtocol $wire,
        private WireClient $client,
        private WakeupTenantSelection $selection,
        private ScopedDatabasePort $db,
        private PgAccessAuthorityRepository $authority,
        private CreateTaskFromSourceRepository $origins,
        private ReadTaskSourceQuery $visibility,
        private Encrypter $cursors,
    ) {}

    public function admit(Request $request): Selection
    {
        $raw = new WireRequest($request->getRealMethod(), $request->getRequestUri(), $request->headers->all(), $request->getContent());
        try {
            $this->client->refuseInsideTransaction();
            if (!$request->isSecure() || $request->method() !== 'POST' || $raw->method !== 'POST'
                || $raw->path !== self::PATH || strlen($raw->body) > 4096) {
                throw self::denied();
            }
            $call = $this->wire->verifyRequest($raw, new WireOperation(self::OPERATION, 'POST', self::PATH, mutation: false));
            $ctx = $call->context;
            if ($ctx->issuerCell !== 'messenger' || $ctx->audienceCell !== 'crm' || $ctx->scopeMode !== ScopeMode::Scoped
                || !$ctx->scopeId || !$ctx->activeRoleId || !$ctx->activeRoleSlug) {
                throw self::denied();
            }
            $tenant = $this->selection->resolve($ctx->accountId, [
                'companyId' => $ctx->scopeId, 'companyMode' => $ctx->scopeMode->value,
                'activeRoleId' => $ctx->activeRoleId, 'activeRoleSlug' => $ctx->activeRoleSlug,
                'orgEpoch' => (string) $ctx->orgEpoch, 'actorId' => $ctx->actorId,
            ], $ctx->incarnation);
            $request->attributes->set(self::class, $call);

            return $tenant;
        } catch (Throwable $error) {
            throw new HttpResponseException(self::response($this->wire->rejectRequest($raw, $error instanceof WireError ? $error : self::denied())));
        }
    }

    public function __invoke(Request $request): Response
    {
        $call = $request->attributes->get(self::class);
        if (!$call instanceof WireCall || $call->operation->name !== self::OPERATION) {
            return new Response('', 403, ['Cache-Control' => 'no-store']);
        }
        try {
            $body = $call->payload();
            $source = (array) ($body->source ?? []);
            $cursor = $body->cursor ?? null;
            $accessEpoch = $body->accessEpoch ?? null;
            if (array_diff(array_keys((array) $body), ['source', 'accessEpoch', 'cursor']) || !CreateTaskFromSourceInput::validReference($source)
                || !is_int($accessEpoch) || $accessEpoch < 1
                || ($cursor !== null && (!is_string($cursor) || strlen($cursor) > 2048))) {
                throw new WireError('invalid_message', 422, 'Invalid message reference.');
            }
            $proof = $this->db->run(fn () => CrmWireRoleProof::resolve($this->db->connection(), $this->authority, $call));
            $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $proof);
            $result = $this->page($call, $proof, $source, $accessEpoch, $cursor);
        } catch (Throwable $error) {
            $failure = match (true) {
                $error instanceof WireError => $error,
                $error instanceof DecryptException => new WireError('invalid_cursor', 422, 'Invalid task cursor.'),
                $error instanceof DomainProblem && $error->httpStatus() < 500 => self::denied(),
                default => new WireError('task_links_unavailable', 503, 'Task links unavailable.', true),
            };
            $result = $this->wire->failure($failure, $call->traceparent);
        } finally {
            $request->attributes->remove(AccessProof::REQUEST_ATTRIBUTE);
        }

        return self::response($this->wire->response($call, $result));
    }

    private function page(WireCall $call, AccessProof $proof, array $source, int $accessEpoch, ?string $cursor): WireResult
    {
        // A continuation is valid only for the same source ACL and current CRM session and role versions.
        $scope = hash('sha256', json_encode([
            $proof->accountId(), $call->context->incarnation, $proof->companyId(), $proof->actorId(), $proof->roleId(),
            $proof->roleRevision(), $proof->policyEpoch(), $proof->accessEpoch(), $proof->orgEpoch(),
            $proof->sessionKey(), $proof->sessionEpoch(), $source['space'], $source['channelId'], $source['messageId'], $accessEpoch,
        ], JSON_THROW_ON_ERROR));
        $after = null;
        if ($cursor !== null) {
            $token = json_decode($this->cursors->decrypt($cursor, false), true);
            if (!is_array($token) || ($token['scope'] ?? null) !== $scope
                || !is_string($token['createdAt'] ?? null) || !is_string($token['id'] ?? null)
                || !\Ramsey\Uuid\Uuid::isValid($token['id'])) {
                throw new WireError('invalid_cursor', 422, 'Invalid task cursor.');
            }
            $after = ['createdAt' => $token['createdAt'], 'id' => $token['id']];
        }
        $rows = $this->db->run(fn () => $this->origins->links($proof->companyId(), $source, $after));
        $links = [];
        foreach (array_slice($rows, 0, 10) as $row) {
            if (!$call->deadline->remainingMs()) {
                throw self::denied();
            }
            try {
                $this->visibility->requireVisible($row->task_id);
                $links[] = ['taskId' => $row->task_id];
            } catch (TaskRuleViolation|WireError $problem) {
                if (!in_array($problem->status, [403, 404], true)) {
                    throw $problem;
                }
            }
        }
        if (!$call->deadline->remainingMs()) {
            throw self::denied();
        }
        $next = count($rows) > 10 ? $this->cursors->encrypt(json_encode([
            'scope' => $scope, 'createdAt' => $rows[9]->created_at, 'id' => $rows[9]->id,
        ], JSON_THROW_ON_ERROR), false) : null;

        return WireResult::applied((object) ['data' => $links, 'next_cursor' => $next]);
    }

    private static function denied(): WireError
    {
        return new WireError('task_links_denied', 403, 'Task links denied.');
    }

    private static function response(WireResponse $response): Response
    {
        return new Response($response->body, $response->status, $response->headers + ['Cache-Control' => 'no-store']);
    }
}
