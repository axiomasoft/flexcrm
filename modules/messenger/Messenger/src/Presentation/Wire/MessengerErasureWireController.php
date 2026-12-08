<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Wire;

use Chatom\Messages\Exceptions\MessageRejectedException;
use Closure;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Http\{ProblemProjector, ProblemProjectorConfig};
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Server\{AuthorizerInterface, AuthzSnapshot, EpochFenceReaderInterface, PgAccessEpochFence, PolicyEpochDriftException, WireActiveSession, WireCall, WireCommandStore, WireKernel};
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\{WireError, WireOperation, WireProtocol, WireRequest, WireResult};
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\MessengerSubjectErasureHandler;
use Illuminate\Database\{ConnectionInterface, DatabaseManager};
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;
use PDOException;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Signed Wire RPC controller for cross-cell 152-FZ subject erasure in Messenger & Notifications.
 */
final readonly class MessengerErasureWireController
{
    public const string PURGE_PATH = '/internal/v1/messenger/erasure/purge-subject';
    public const string PURGE_OPERATION = 'messenger.erasure.purge_subject';
    public const string STATUS_PATH = '/internal/v1/messenger/erasure/{erasure_job_id}';
    public const string STATUS_OPERATION = 'messenger.erasure.get_status';

    /** @var list<string> */
    private const array ALLOWED_CELLS = ['central', 'crm', 'feed'];

    public function __construct(
        private DatabaseManager $database,
        private CellProcessScope $scopes,
        private PgAccessEpochFence $fence,
        private MessengerSubjectErasureHandler $handler,
        private ?WireProtocol $protocol = null,
    ) {}

    public function purgeSubject(Request $request): Response
    {
        if (strlen($request->getContent()) > 16384) {
            $wireRequest = new WireRequest($request->method(), self::PURGE_PATH, $request->headers->all(), $request->getContent());
            $projector = new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:'));
            $traceId = (string) ($request->headers->get('traceparent') ?: Uuid::uuid7()->toString());
            $signed = $projector->toSignedWireRejection(
                new DomainProblem(ProblemCategory::Validation, 'messenger.erasure_request_too_large', 'Erasure payload is too large.', httpStatusOverride: 413),
                $this->wireProtocol(),
                $wireRequest,
                $traceId,
            );

            return new Response($signed['body'], $signed['status'], $signed['headers']);
        }

        $db = $this->database->connection('pgsql');
        $admission = $this->admission($db);
        $scope = null;
        $kernel = new WireKernel(
            $this->wireProtocol(),
            $db,
            new WireCommandStore('messenger', 'msg_wire_commands', false),
            $admission['authorizer'],
            $admission['fence'],
            static function (WireCall $call) use ($admission, &$scope): ScopeContext {
                return $scope = ($admission['scope'])($call);
            },
        );

        $result = $kernel->handle(
            new WireRequest($request->method(), self::PURGE_PATH, $request->headers->all(), $request->getContent()),
            new WireOperation(self::PURGE_OPERATION, 'POST', self::PURGE_PATH),
            function (WireCall $call) use (&$scope): WireResult {
                $payload = $call->payload();
                $jobId = $payload->erasure_job_id ?? null;
                $subjectId = $payload->subject_id ?? null;
                $subjectType = $payload->subject_type ?? null;
                $erasureMode = $payload->erasure_mode ?? null;
                $filesTerminal = $payload->files_terminal ?? false;
                $heldArtifacts = $payload->held_artifacts ?? null;
                if ($filesTerminal === false && !property_exists($payload, 'held_artifacts')) {
                    $heldArtifacts = [];
                }
                if (!is_string($jobId) || !Uuid::isValid($jobId)
                    || !is_string($subjectId) || !Uuid::isValid($subjectId)
                    || !is_string($subjectType) || !is_string($erasureMode)
                    || !is_array($heldArtifacts) || !array_is_list($heldArtifacts)
                    || !array_all($heldArtifacts, static fn (mixed $hold): bool => $hold instanceof \stdClass
                        && is_string($hold->node_id ?? null) && Uuid::isValid($hold->node_id))
                    || !is_bool($filesTerminal)) {
                    throw new WireError('invalid_erasure_request', 422, 'Malformed Messenger erasure request.');
                }

                if ($subjectType === 'user') {
                    throw new WireError(
                        'user_erasure_wire_boundary_pending',
                        501,
                        'User erasure over Wire awaits owner sign-off on subject binding, Files receipt contract, and post-commit worker handoff.',
                    );
                }
                if ($subjectType !== 'external_contact' || !in_array($erasureMode, ['anonymize_business_context', 'full_purge'], true)) {
                    throw new WireError('invalid_erasure_request', 422, 'Unsupported Messenger erasure subject or mode.');
                }

                try {
                    $receipt = $this->handler->purgeExternalContactInTransaction(
                        $scope,
                        $jobId,
                        $subjectId,
                        $erasureMode,
                    );
                } catch (MessageRejectedException $veto) {
                    throw new WireError('attachment_custody_veto', 423, $veto->getMessage());
                } catch (InvalidArgumentException $invalid) {
                    throw new WireError('invalid_erasure_request', 422, $invalid->getMessage());
                } catch (LogicException $conflict) {
                    throw new WireError('erasure_conflict', 409, $conflict->getMessage());
                }

                return WireResult::applied((object) [
                    'cell' => 'messenger',
                    'operation_id' => $receipt['erasure_job_id'],
                    'status' => $receipt['status'],
                    'spaces_checked' => $receipt['spaces_checked'],
                ], $receipt['status'] === 'accepted' ? 202 : 200);
            },
        );

        return new Response($result->body, $result->status, $result->headers);
    }

    public function getStatus(Request $request, string $erasureJobId): Response
    {
        if (!Uuid::isValid($erasureJobId)) {
            $wireRequest = new WireRequest($request->method(), '/internal/v1/messenger/erasure/'.$erasureJobId, $request->headers->all(), $request->getContent());
            $projector = new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:'));
            $traceId = (string) ($request->headers->get('traceparent') ?: Uuid::uuid7()->toString());
            $signed = $projector->toSignedWireRejection(
                new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_erasure_job', 'Malformed erasure_job_id.'),
                $this->wireProtocol(),
                $wireRequest,
                $traceId,
            );

            return new Response($signed['body'], $signed['status'], $signed['headers']);
        }

        $db = $this->database->connection('pgsql');
        $admission = $this->admission($db);
        $scope = null;
        $path = '/internal/v1/messenger/erasure/'.$erasureJobId;
        $kernel = new WireKernel(
            $this->wireProtocol(requireReadReplayProtection: false),
            $db,
            new WireCommandStore('messenger', 'msg_wire_commands', false),
            $admission['authorizer'],
            $admission['fence'],
            static function (WireCall $call) use ($admission, &$scope): ScopeContext {
                return $scope = ($admission['scope'])($call);
            },
        );

        $result = $kernel->handle(
            new WireRequest($request->method(), $path, $request->headers->all(), $request->getContent()),
            new WireOperation(self::STATUS_OPERATION, 'GET', $path, mutation: false),
            function () use (&$scope, $erasureJobId): WireResult {
                $status = $this->handler->getStatusInTransaction($scope, $erasureJobId);
                if ($status === null) {
                    throw new WireError('erasure_job_not_found', 404, 'Messenger erasure job not found.');
                }

                return WireResult::applied((object) [
                    'cell' => 'messenger',
                    'operation_id' => $status['erasure_job_id'],
                    'status' => $status['status'],
                    'spaces_checked' => $status['spaces_checked'],
                ], 200);
            },
        );

        return new Response($result->body, $result->status, $result->headers);
    }

    private function wireProtocol(bool $requireReadReplayProtection = true): WireProtocol
    {
        if ($this->protocol !== null) {
            return $this->protocol;
        }

        $dir = (string) (getenv('MESSENGER_WIRE_KEY_DIR') ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/messenger/wire');

        return new WireProtocol(
            new WireHeaderConfig(
                'FlexCrm',
                'messenger',
                ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
                'central',
                signatureSuffix: 'Context-Sig',
                scopeIdClaim: 'company_id',
                scopeModeClaim: 'company_mode',
            ),
            new MountedWireKeys(new FileSecrets($dir)),
            requireReadReplayProtection: $requireReadReplayProtection,
        );
    }

    /** @return array{scope: Closure(WireCall): ScopeContext, authorizer: AuthorizerInterface, fence: EpochFenceReaderInterface} */
    private function admission(ConnectionInterface $db): array
    {
        $scopes = $this->scopes;
        $fence = $this->fence;
        $allowedCells = self::ALLOWED_CELLS;

        $authorizer = new class($scopes, $fence, $allowedCells) implements AuthorizerInterface, EpochFenceReaderInterface {
            /** @param list<string> $allowedCells */
            public function __construct(
                private readonly CellProcessScope $scopes,
                private readonly PgAccessEpochFence $fence,
                private readonly array $allowedCells,
            ) {}

            public function scopeForCall(WireCall $call): ScopeContext
            {
                if (!in_array($call->context->issuerCell, $this->allowedCells, true)) {
                    throw new WireError('erasure_access_denied', 403, 'Messenger erasure caller is not admitted.');
                }

                try {
                    return $this->scopes->forIdentity(
                        $call->context,
                        $call->context->scopeId === null ? [] : [$call->context->scopeId],
                        $call->deadline->statementTimeoutMs(),
                    );
                } catch (Throwable) {
                    throw new WireError('erasure_access_denied', 403, 'Messenger erasure scope is invalid.');
                }
            }

            public function authorize(WireCall $call, ScopeContext $scope): AuthzSnapshot
            {
                $c = $call->context;

                return new AuthzSnapshot($c->policyEpoch, $c->roleRevision, $c->accessEpoch, $c->orgEpoch);
            }

            public function assertCurrent(ConnectionInterface $transaction, WireCall $call, AuthzSnapshot $snapshot): void
            {
                $payload = $call->payload();
                if (is_string($payload->session_key ?? null) && is_string($payload->channel ?? null)) {
                    $session = WireActiveSession::from($payload->session_key, $payload->channel);
                    $this->fence->assertCurrent($transaction, $call->context, $session, $snapshot);

                    return;
                }

                if ($transaction->transactionLevel() !== 1
                    || $snapshot->activeRoleVersion < 1
                    || $snapshot->activeRoleVersion !== $call->context->roleRevision) {
                    throw new PolicyEpochDriftException();
                }

                $transaction->statement("SET LOCAL lock_timeout = '1ms'");
                try {
                    $row = $transaction->selectOne(
                        'SELECT matched FROM access.verify_epoch_fence_v1(?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::bigint, ?::bigint, ?::bigint, ?::bigint)',
                        [
                            $call->context->accountId,
                            $call->context->scopeId,
                            $call->context->actorId,
                            $call->context->activeRoleId,
                            $snapshot->accessEpoch,
                            $snapshot->policyEpoch,
                            $snapshot->activeRoleVersion,
                            $snapshot->orgEpoch,
                        ],
                        false,
                    );
                } catch (PDOException $error) {
                    $state = $error->errorInfo[0] ?? null;
                    $detail = $error->errorInfo[2] ?? '';
                    if ($state === '55P03'
                        || ($state === 'P0001' && is_string($detail) && preg_match('/\AERROR:\s+(?:stale_authz_fence|authorization_stale_revoked)(?:[:\s]|\z)/', $detail) === 1)) {
                        throw new PolicyEpochDriftException();
                    }

                    throw $error;
                }

                if ($row === null || ($row->matched ?? false) !== true) {
                    throw new PolicyEpochDriftException();
                }
            }
        };

        return [
            'scope' => $authorizer->scopeForCall(...),
            'authorizer' => $authorizer,
            'fence' => $authorizer,
        ];
    }
}
