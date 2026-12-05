<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Wire;

use Closure;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode};
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Http\{ProblemProjector, ProblemProjectorConfig};
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Server\{AuthorizerInterface, AuthzSnapshot, EpochFenceReaderInterface, PgAccessEpochFence, WireActiveSession, WireCall, WireCommandStore, WireKernel};
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\{WireError, WireOperation, WireProtocol, WireRequest, WireResult};
use FlexCrm\Modules\Messenger\Application\Actions\AppendStructuredBlocksAction;
use FlexCrm\Modules\Messenger\Application\Dto\AppendStructuredBlocksInput;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Illuminate\Database\{ConnectionInterface, DatabaseManager};
use Illuminate\Http\Request;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Signed Wire RPC controller for AI -> Messenger structured block delivery (`S01`, `S08`, `S11`).
 */
final readonly class AppendStructuredBlocksWireController
{
    public const string PATH = '/internal/v1/messenger/messages/append-structured-blocks';
    public const string OPERATION = 'messenger.messages.append_structured_blocks';

    public function __construct(
        private DatabaseManager $database,
        private CellProcessScope $scopes,
        private PgAccessEpochFence $fence,
        private AppendStructuredBlocksAction $action,
        private ?WireProtocol $protocol = null,
    ) {}

    public function __invoke(Request $request): Response
    {
        if (strlen($request->getContent()) > 131_072) {
            $wireRequest = new WireRequest($request->method(), self::PATH, $request->headers->all(), $request->getContent());
            $projector = new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:'));
            $traceId = (string) ($request->headers->get('traceparent') ?: Uuid::uuid7()->toString());
            $signed = $projector->toSignedWireRejection(
                new DomainProblem(ProblemCategory::Validation, 'messenger.payload_too_large', 'Structured blocks payload exceeds limit.', httpStatusOverride: 413),
                $this->wireProtocol(),
                $wireRequest,
                $traceId,
            );

            return new Response($signed['body'], $signed['status'], $signed['headers']);
        }

        $db = $this->database->connection('pgsql');
        $admission = $this->admission();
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
            new WireRequest($request->method(), self::PATH, $request->headers->all(), $request->getContent()),
            new WireOperation(self::OPERATION, 'POST', self::PATH, mutation: true),
            function (WireCall $call) use (&$scope): WireResult {
                $payload = $call->payload();
                $channelId = $payload->channel_id ?? ($payload->thread_id ?? null);
                $runId = $payload->run_id ?? null;
                $clientMessageId = $payload->client_message_id ?? ($call->idempotencyKey ?? null);
                $space = $payload->space ?? 'default';
                $rawBlocks = $payload->blocks ?? ($payload->blocks_json ?? null);

                if (!is_string($channelId) || !Uuid::isValid($channelId)
                    || !is_string($clientMessageId) || trim($clientMessageId) === ''
                    || !is_string($space)
                    || !is_array($rawBlocks) || $rawBlocks === []
                    || ($runId !== null && (!is_string($runId) || !Uuid::isValid($runId)))) {
                    throw new WireError('invalid_structured_blocks', 422, 'Malformed structured blocks Wire payload.');
                }

                $blocksJson = [];
                foreach ($rawBlocks as $block) {
                    if (is_string($block)) {
                        $blocksJson[] = $block;
                    } elseif (is_object($block) || is_array($block)) {
                        $blocksJson[] = json_encode($block, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    } else {
                        throw new WireError('invalid_structured_blocks', 422, 'Each structured block must be a JSON object or JSON string.');
                    }
                }

                $ctx = $this->operationContext($call, $scope);
                try {
                    $output = $this->action->executeInSpace(
                        new AppendStructuredBlocksInput($channelId, $clientMessageId, $blocksJson),
                        $ctx,
                        $space,
                        $runId,
                    );
                } catch (DomainProblem $problem) {
                    throw new WireError($problem->errorCode, $problem->httpStatus(), $problem->getMessage());
                }

                return WireResult::applied((object) [
                    'message_id' => $output->messageId,
                    'channel_id' => $output->channelId,
                    'position' => $output->position,
                    'space' => $space,
                    'blocks_count' => count($blocksJson),
                ], 200);
            },
        );

        return new Response($result->body, $result->status, $result->headers);
    }

    private function operationContext(WireCall $call, ?ScopeContext $scope): OperationContext
    {
        $claims = $call->context;
        if ($scope === null || $claims->actorId === null || $claims->scopeId === null) {
            throw new WireError('forbidden_issuer', 403, 'Verified actor and company scope are required.');
        }

        return new OperationContext(
            accountId: SdkUuidV7::fromString($claims->accountId),
            activeCompanyId: SdkUuidV7::fromString($claims->scopeId),
            companyMode: $claims->scopeMode->value,
            visibleCompanyIds: [$claims->scopeId],
            actorUserId: SdkUuidV7::fromString($claims->actorId),
            activeRoleId: $claims->activeRoleId !== null ? SdkUuidV7::fromString($claims->activeRoleId) : null,
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base'],
            policyEpoch: $claims->policyEpoch,
            operationId: SdkUuidV7::fromString($call->operationId),
            idempotencyKey: $call->idempotencyKey,
            traceparent: $call->traceparent,
            deadlineMonotonicNs: (int) hrtime(true) + ($call->deadline->statementTimeoutMs() * 1_000_000),
            channel: 'wire',
            callerCell: $claims->issuerCell,
        );
    }

    private function wireProtocol(): WireProtocol
    {
        if ($this->protocol !== null) {
            return $this->protocol;
        }

        $dir = config('messenger.wire_key_directory');
        if (!is_string($dir) || $dir === '') {
            $dir = (string) (getenv('MESSENGER_WIRE_KEY_DIR') ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/messenger/wire');
        }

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
        );
    }

    /** @return array{scope: Closure(WireCall): ScopeContext, authorizer: AuthorizerInterface, fence: EpochFenceReaderInterface} */
    private function admission(): array
    {
        $scopes = $this->scopes;
        $fence = $this->fence;

        $authorizer = new class($scopes, $fence) implements AuthorizerInterface, EpochFenceReaderInterface {
            public function __construct(
                private readonly CellProcessScope $scopes,
                private readonly PgAccessEpochFence $fence,
            ) {}

            public function scopeForCall(WireCall $call): ScopeContext
            {
                if ($call->context->issuerCell !== 'ai'
                    || $call->context->scopeMode !== ScopeMode::Scoped
                    || $call->context->scopeId === null
                    || $call->context->actorId === null) {
                    throw new WireError('forbidden_issuer', 403, 'Structured block delivery requires the AI cell with a scoped company and actor.');
                }

                try {
                    $resolved = $this->scopes->forIdentity(
                        $call->context,
                        [$call->context->scopeId],
                        $call->deadline->statementTimeoutMs(),
                    );

                    return new ScopeContext(
                        $resolved->gucPrefix,
                        $resolved->accountId,
                        $resolved->incarnation,
                        $resolved->scopeId,
                        $resolved->scopeMode,
                        $resolved->visibleScopeIds,
                        $resolved->actorId,
                        $resolved->activeRoleId,
                        SchemaSearchPath::from(['messenger', 'notifications', 'ext', 'pg_temp']),
                        activeRoleSlug: $resolved->activeRoleSlug,
                        scopeGucNoun: $resolved->scopeGucNoun,
                        binding: $resolved->binding,
                        statementTimeoutMs: $resolved->statementTimeoutMs,
                    );
                } catch (Throwable) {
                    throw new WireError('forbidden_issuer', 403, 'Messenger scope verification failed.');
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
                $runId = is_string($payload->run_id ?? null) && $payload->run_id !== '' ? $payload->run_id : $call->operationId;
                $session = WireActiveSession::from(
                    $payload->session_key ?? 'ai-run:'.$runId,
                    $payload->channel ?? 'queue_job',
                );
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
