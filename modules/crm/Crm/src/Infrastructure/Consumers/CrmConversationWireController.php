<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Infrastructure\Consumers;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Server\WireReplayRace;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Crm\Application\Conversation\Actions\ResolveInboundConversationAction;
use FlexCrm\Modules\Crm\Application\Wakeups\Ports\RelationsSweepPort;
use FlexCrm\Modules\Crm\Contracts\CrmProblem;
use FlexCrm\Modules\Crm\Domain\Contact\ChannelNormalizer;
use FlexCrm\Modules\Crm\Domain\Conversation\ConversationChannel;
use FlexCrm\Modules\Crm\Domain\Conversation\InboundConversation;
use FlexCrm\Modules\Crm\Domain\Relation\RelationEndpoint;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgDirectoryRepositoryPort;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\Selection;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;

final readonly class CrmConversationWireController
{
    public const string RESOLVE = '/internal/v1/crm/resolve-inbound-conversation';
    public const string EXISTS = '/internal/v1/entities/exists-batch';

    public function __construct(
        private WireProtocol $wire,
        private WireClient $client,
        private CrmTenantSelection $selections,
        private ScopedDatabasePort $transactions,
        private OrgDirectoryRepositoryPort $directory,
        private ResolveInboundConversationAction $resolve,
        private RelationsSweepPort $entities,
        private WireCommandStore $store = new WireCommandStore('crm', 'crm_inbox_wire_commands', false),
    ) {}

    public static function matches(Request $request): bool
    {
        return $request->isMethod('POST') && in_array($request->getPathInfo(), [self::RESOLVE, self::EXISTS], true);
    }

    public function admit(Request $request): Selection
    {
        try {
            $this->client->refuseInsideTransaction();
            $path = $request->getPathInfo();
            $mutation = $path === self::RESOLVE;
            if (strlen($request->getContent()) > 65536) {
                throw new WireError('payload_too_large', 413, 'CRM Wire input exceeds 64 KiB.');
            }
            $headers = $request->headers->all();
            $signature = strtolower($this->wire->headers->signature());
            if ($signature !== 'flexcrm-signature' && isset($headers['flexcrm-signature'])) {
                if (count($headers['flexcrm-signature']) !== 1
                    || (isset($headers[$signature]) && $headers[$signature] !== $headers['flexcrm-signature'])) {
                    throw new WireError('invalid_signature', 401, 'Conflicting Wire signatures.');
                }
                $headers[$signature] = $headers['flexcrm-signature'];
            }
            $call = $this->wire->verifyRequest(
                new WireRequest($request->method(), $path, $headers, $request->getContent()),
                new WireOperation($mutation ? 'crm.crm.resolve_inbound_conversation' : 'crm.entities.exists_batch', 'POST', $path, $mutation),
            );
            $claims = $call->context;
            $issuers = $mutation ? ['comms'] : ['comms', 'files'];
            if (!in_array($claims->issuerCell, $issuers, true) || $claims->companyMode->isSystem()
                || $claims->companyId === null || $claims->activeRoleId === null || $claims->activeRoleSlug === null) {
                throw new WireError('issuer_forbidden', 403, 'The operation requires an authorized company-scoped issuer.');
            }
            $selection = $this->selections->resolve($claims->accountId, [
                'companyId' => $claims->companyId, 'companyMode' => $claims->companyMode->value,
                'activeRoleId' => $claims->activeRoleId, 'activeRoleSlug' => $claims->activeRoleSlug,
                'orgEpoch' => (string) $claims->orgEpoch, 'actorId' => $claims->actorId,
            ], $claims->incarnation);
            $request->attributes->set(self::class, $call);

            return $selection;
        } catch (WireError $error) {
            throw new HttpResponseException(self::response($this->wire->badRequest($error)));
        } catch (ContextDenied) {
            throw new HttpResponseException(self::response($this->wire->badRequest(
                new WireError('tenant_scope_mismatch', 403, 'Wire claims do not match the admitted runtime scope.'),
            )));
        } catch (ContextUnavailable) {
            throw new HttpResponseException(self::response($this->wire->badRequest(self::unavailable())));
        }
    }

    public function __invoke(Request $request): Response
    {
        $call = $request->attributes->get(self::class);
        if (!$call instanceof WireCall) {
            return self::response($this->wire->badRequest(new WireError('scope_required', 403, 'CRM Wire admission is required.')));
        }

        try {
            $this->client->refuseInsideTransaction();
            $input = $call->operation->mutation ? self::inbound((array) $call->payload()) : self::references((array) $call->payload());
            $result = $this->transactions->run(fn (): WireResult => $this->execute($call, $input));
        } catch (WireReplayRace $race) {
            $result = $race->replay;
        } catch (\InvalidArgumentException) {
            $result = $this->wire->failure(new WireError('validation_failed', 422, 'Invalid CRM Wire input.'), $call->traceparent);
        } catch (CrmProblem $error) {
            $result = $this->wire->failure(new WireError($error->errorCode, $error->status, $error->getMessage(), $error->retryable), $call->traceparent);
        } catch (WireError $error) {
            $result = $this->wire->failure($error, $call->traceparent);
        } catch (QueryException $error) {
            $result = $this->wire->failure(($error->errorInfo[0] ?? null) === '57014' ? WireDeadlineBudget::exceeded() : self::unavailable(), $call->traceparent);
        }

        return self::response($this->wire->response($call, $result));
    }

    /** @param list<array{entity_type: string, entity_id: string}>|InboundConversation $input */
    private function execute(WireCall $call, array|InboundConversation $input): WireResult
    {
        $scope = $this->transactions->scope();
        $claims = $call->context;
        $db = $this->transactions->connection();
        if ($scope->accountId !== $claims->accountId || $scope->scopeId !== $claims->companyId || $scope->scopeId === null
            || $scope->incarnation !== $claims->incarnation || $scope->scopeMode !== $claims->companyMode
            || $scope->actorId !== $claims->actorId || $scope->activeRoleId !== $claims->activeRoleId
            || $scope->activeRoleSlug !== $claims->activeRoleSlug
            || $db->scalar("SELECT current_user = 'crm_core_runtime' AND session_user = current_user", [], false) !== true) {
            throw new WireError('tenant_scope_mismatch', 403, 'Wire claims do not match the verified database binding.');
        }
        $this->pinDeadline($call);
        $authority = $this->directory->wireAuthority($claims->accountId, $claims->actorId, $call->deadline->statementTimeoutMs());
        if (!$authority['active'] || $authority['policy_epoch'] !== $claims->policyEpoch || $authority['org_epoch'] !== $claims->orgEpoch) {
            throw new WireError('authorization_changed', 409, 'Tenant authorization has changed.', true);
        }
        if ($input instanceof InboundConversation) {
            $this->store->tryLock($db, $call);
            $replay = $this->store->observeReplay($db, $call);
            if ($replay !== null) {
                return $replay;
            }
            $this->pinDeadline($call);
            $receipt = $this->resolve->execute($db, $scope->scopeId, $input);
            $result = WireResult::applied((object) $receipt);
            $this->pinDeadline($call);
            $this->store->remember($db, $call, $result);

            return $result;
        }

        $this->pinDeadline($call);
        $present = $this->entities->existsBatch($db, $scope->scopeId, $input);
        $existing = $orphaned = [];
        foreach ($input as $ref) {
            if (($present[$ref['entity_type'].':'.$ref['entity_id']] ?? false) === true) {
                $existing[] = $ref['entity_id'];
            } else {
                $orphaned[] = $ref['entity_id'];
            }
        }
        $this->pinDeadline($call);

        return WireResult::applied((object) ['existing_ids' => $existing, 'orphaned_ids' => $orphaned]);
    }

    private function pinDeadline(WireCall $call): void
    {
        $this->transactions->connection()->selectOne("SELECT pg_catalog.set_config('statement_timeout', ?, true)",
            [(string) $call->deadline->statementTimeoutMs()], false);
    }

    /** @param array<string, mixed> $data */
    private static function inbound(array $data): InboundConversation
    {
        $rules = [
            'channel_type' => ['required', 'in:email,chat,messenger,form,call,sms'],
            'external_thread_key' => ['required', 'string', 'max:255'],
            'external_channel_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'chatom_channel_id' => ['sometimes', 'nullable', 'uuid'],
            'received_at' => ['required', 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s\Z,Y-m-d\TH:i:s.u\Z'],
            'email' => ['sometimes', 'required', 'string', 'max:320', 'prohibits:phone'],
            'phone' => ['sometimes', 'required', 'string', 'max:64', 'prohibits:email'],
        ];
        $validator = Validator::make($data, $rules);
        if ($validator->fails() || array_diff_key($data, $rules) !== []) {
            throw CrmProblem::invalidInput();
        }
        $identity = isset($data['email']) ? 'email' : (isset($data['phone']) ? 'phone' : null);

        return new InboundConversation(
            ConversationChannel::from($data['channel_type']), $data['external_thread_key'], new DateTimeImmutable($data['received_at']),
            $data['external_channel_id'] ?? null, $data['chatom_channel_id'] ?? null, $identity,
            match ($identity) {
                'email' => ChannelNormalizer::email($data['email']),
                'phone' => ChannelNormalizer::phone($data['phone']),
                null => null,
            },
        );
    }

    /** @param array<string, mixed> $data @return list<array{entity_type: string, entity_id: string}> */
    private static function references(array $data): array
    {
        $refs = $data['refs'] ?? null;
        if (count($data) !== 1 || !is_array($refs) || !array_is_list($refs) || count($refs) > 500) {
            throw CrmProblem::invalidInput();
        }
        $result = [];
        foreach ($refs as $ref) {
            if (!$ref instanceof \stdClass || count((array) $ref) !== 2 || !is_string($ref->entity_type ?? null) || !is_string($ref->entity_id ?? null)) {
                throw CrmProblem::invalidInput();
            }
            $endpoint = new RelationEndpoint($ref->entity_type, strtolower($ref->entity_id));
            $result[] = ['entity_type' => $endpoint->type, 'entity_id' => $endpoint->id];
        }

        return $result;
    }

    private static function response(WireResponse $response): Response
    {
        return new Response($response->body, $response->status, $response->headers);
    }

    private static function unavailable(): WireError
    {
        return new WireError('crm_unavailable', 503, 'CRM Wire is temporarily unavailable.', true);
    }
}
