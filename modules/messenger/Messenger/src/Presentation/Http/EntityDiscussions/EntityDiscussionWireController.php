<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\EntityDiscussions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Http\{ProblemProjector, ProblemProjectorConfig};
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireSignatureVerifier;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\CheckEntityChannelsExistAction;
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\EnsureEntityChannelHandler;
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\RevokeEntityChannelAccessAction;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Wire\EntityDiscussionNonceStore;
use FlexCrm\Modules\Messenger\Infrastructure\Wire\MessengerWire;
use Illuminate\Http\Request;
use Ramsey\Uuid\Uuid;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class EntityDiscussionWireController
{
    public const array OPERATIONS = [
        'ensure-entity-channel' => 'ensure_entity_channel',
        'revoke-entity-channel-access' => 'revoke_entity_channel_access',
        'entities/exists-batch' => 'entities_exists_batch',
    ];

    public function __construct(
        private ConnectionHygiene $hygiene,
        private EntityDiscussionNonceStore $nonces,
        private EnsureEntityChannelHandler $ensure,
        private RevokeEntityChannelAccessAction $revoke,
        private CheckEntityChannelsExistAction $exists,
    ) {}

    public function __invoke(Request $request): Response
    {
        $protocol = new WireProtocol(
            MessengerWire::headers(),
            new MountedWireKeys(new FileSecrets((string) (getenv('MESSENGER_WIRE_KEY_DIR') ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/messenger/wire'))),
            nonceStore: $this->nonces,
        );
        $path = $request->getPathInfo();
        $wireRequest = new WireRequest($request->method(), $path, $request->headers->all(), $request->getContent());
        $projector = new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:'));
        $traceId = (string) ($request->headers->get('traceparent') ?: Uuid::uuid7()->toString());
        $call = null;

        try {
            $this->hygiene->assertIdle();
            $slug = match (true) {
                str_starts_with($path, '/internal/v1/messenger/') => substr($path, strlen('/internal/v1/messenger/')),
                str_starts_with($path, '/internal/v1/comms/') => substr($path, strlen('/internal/v1/comms/')),
                default => '',
            };
            if (strlen($request->getContent()) > 100_000 || !isset(self::OPERATIONS[$slug])) {
                throw new DomainProblem(ProblemCategory::Validation, 'messenger.validation_failed', 'Invalid discussion operation.');
            }
            $operation = new WireOperation('messenger.channels.'.self::OPERATIONS[$slug], 'POST', $path, mutation: $slug !== 'entities/exists-batch');
            $call = $protocol->verifyRequest($wireRequest, $operation);
            $access = $request->attributes->get(MessengerAccess::class);
            $this->assertAdmitted($call, $access, $slug);
            // WireProtocol already claims nonces for reads.
            if ($operation->mutation && !$this->nonces->claimOnce(
                'messenger:'.$call->context->issuerCell, $call->context->nonce, WireSignatureVerifier::NONCE_TTL_MS,
            )) {
                throw new WireError('wire_replay_detected', 409, 'The signed nonce has already been used.');
            }
            $result = WireResult::applied((object) $this->dispatch($call, $access, $slug));
        } catch (WireError $error) {
            $result = $protocol->failure($error, $call?->traceparent);
        } catch (DomainProblem $problem) {
            $signed = $projector->toSignedWireRejection($problem, $protocol, $wireRequest, $traceId);

            return new Response($signed['body'], $signed['status'], $signed['headers']);
        } catch (Throwable) {
            $signed = $projector->toSignedWireRejection(
                new DomainProblem(ProblemCategory::Unavailable, 'messenger.wire_unavailable', 'Discussion operation unavailable.'),
                $protocol,
                $wireRequest,
                $traceId,
            );

            return new Response($signed['body'], $signed['status'], $signed['headers']);
        }

        $response = $call === null ? $protocol->badRequest(new WireError(
            $result->problem->error_code ?? 'invalid_wire_request', $result->status, 'Request did not pass Wire admission.',
        )) : $protocol->response($call, $result);

        return new Response($response->body, $response->status, $response->headers);
    }

    private function assertAdmitted(WireCall $call, mixed $access, string $slug): void
    {
        $context = $call->context;
        $issuers = $slug === 'entities/exists-batch' ? ['crm'] : ['crm', 'files'];
        if (!in_array($context->issuerCell, $issuers, true) || !$access instanceof MessengerAccess
            || $context->accountId !== $access->scope->accountId || $context->incarnation !== $access->scope->incarnation
            || $context->scopeId !== $access->companyId || $context->actorId !== $access->actorId
            || $context->activeRoleId !== $access->scope->activeRoleId || $context->scopeMode !== $access->scope->scopeMode) {
            throw new WireError('tenant_scope_mismatch', 403, 'The signed context does not match the admitted company and role.');
        }
    }

    private function dispatch(WireCall $call, MessengerAccess $access, string $slug): array
    {
        $payload = $call->payload();
        if ($slug === 'entities/exists-batch') {
            if (!is_array($payload->entities ?? null) || count($payload->entities) > 500) {
                throw new DomainProblem(ProblemCategory::Validation, 'messenger.validation_failed', 'Invalid entities batch payload.');
            }

            return ['results' => (object) $this->exists->handle($access, array_map($this->reference(...), $payload->entities))];
        }

        $entity = $this->reference($payload);
        if ($slug === 'revoke-entity-channel-access') {
            if (!EntityReference::isUuid($payload->user_id ?? null) || !is_int($payload->expected_acl_version ?? null)
                || $payload->expected_acl_version < 1) {
                throw new DomainProblem(ProblemCategory::Validation, 'messenger.validation_failed', 'Invalid revoke entity channel payload.');
            }

            return ['acl_version' => $this->revoke->handle($access, $entity, $payload->user_id, $payload->expected_acl_version)];
        }

        $channel = $this->ensure->handle($access, $entity);

        return ['channel_id' => $channel->channelId, 'acl_version' => $channel->aclVersion];
    }

    private function reference(mixed $payload): EntityReference
    {
        if (!$payload instanceof stdClass || !is_string($payload->entity_type ?? null) || !is_string($payload->entity_id ?? null)) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.validation_failed', 'Invalid entity reference payload.');
        }

        return new EntityReference($payload->entity_type, $payload->entity_id);
    }
}
