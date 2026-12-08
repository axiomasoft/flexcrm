<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Wire;

use Closure;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Http\{ProblemProjector, ProblemProjectorConfig};
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Server\{AuthorizerInterface, AuthzSnapshot, EpochFenceReaderInterface, PgAccessEpochFence, WireActiveSession, WireCall, WireCommandStore, WireKernel};
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\{WireError, WireOperation, WireProtocol, WireRequest, WireResult};
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\MessengerSubjectErasureHandler;
use Illuminate\Database\{ConnectionInterface, DatabaseManager};
use Illuminate\Http\Request;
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

                $receipt = $this->handler->purgeSubject(
                    $scope,
                    $jobId,
                    $subjectId,
                    $subjectType,
                    $erasureMode,
                    array_map(static fn (mixed $item): array => (array) $item, $heldArtifacts),
                    $filesTerminal,
                );

                return WireResult::applied((object) $receipt, $receipt['status'] === 'accepted' ? 202 : 200);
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
            new WireRequest($request->method(), $path, $request->headers->all(), $request->getContent()),
            new WireOperation(self::STATUS_OPERATION, 'GET', $path, mutation: false),
            function () use (&$scope, $erasureJobId): WireResult {
                $status = $this->handler->getStatus($scope, $erasureJobId);
                if ($status === null) {
                    throw new WireError('erasure_job_not_found', 404, 'Messenger erasure job not found.');
                }

                return WireResult::applied((object) $status, 200);
            },
        );

        return new Response($result->body, $result->status, $result->headers);
    }

    private function wireProtocol(): WireProtocol
    {
        if ($this->protocol !== null) {
            return $this->protocol;
        }

        return new WireProtocol(
            new WireHeaderConfig(
                'FlexCrm',
                'messenger',
                ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
                'central',
                scopeIdClaim: 'company_id',
                scopeModeClaim: 'company_mode',
            ),
            new MountedWireKeys(new FileSecrets((string) (getenv('MESSENGER_WIRE_KEY_DIR') ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/messenger/wire'))),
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
                $session = WireActiveSession::from($payload->session_key ?? null, $payload->channel ?? null);
                $this->fence->assertCurrent($transaction, $call->context, $session, $snapshot);
            }
        };

        return [
            'scope' => $authorizer->scopeForCall(...),
            'authorizer' => $authorizer,
            'fence' => $authorizer,
        ];
    }
}
