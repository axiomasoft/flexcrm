<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure;

use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Server\WireReplayRace;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Identity\Contracts\RequiresInvitationIssuerContext;
use FlexCrm\Modules\Identity\Contracts\SignedIdentityTokens;
use FlexCrm\Modules\Identity\Domain\Identifier;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;

final readonly class IdentityWireEndpoint
{
    public const OPERATIONS = [
        'revoke-membership' => true, 'issue-invitation' => true, 'mint-assertion' => false,
        'fetch-profile' => false, 'list-tokens' => false, 'issue-token' => true, 'revoke-token' => true,
    ];

    public function __construct(
        private WireProtocol $wire,
        private WireCommandStore $commands,
        private IdentityDatabase $database,
        private MembershipService $memberships,
        private IdentityWireOperations $operations,
        private SignedIdentityTokens $signer,
        private RedisRevocation $proof,
    ) {}

    public function handle(Request $request): Response
    {
        $operation = $request->route()->getName();
        $slug = str_replace('_', '-', substr($operation, strlen('cp.identity.')));
        $path = '/internal/v1/identity/'.$slug;
        try {
            $this->database->refuseInsideTransaction('wire_inside_transaction');
            $json = $request->getContent();
            if (strlen($json) > 32768) {
                throw new WireError('identity_payload_too_large', 413, 'Identity request exceeds its maximum size.');
            }
            $call = $this->wire->verifyRequest(
                new WireRequest($request->method(), $request->getPathInfo(), $request->headers->all(), $json),
                new WireOperation($operation, 'POST', $path, self::OPERATIONS[$slug], accountLevel: true),
            );
        } catch (WireError $error) {
            return $this->http($this->wire->badRequest($error));
        } catch (DomainProblem $error) {
            return $this->http($this->wire->badRequest(new WireError($error->errorCode, $error->httpStatus(), 'Identity operation unavailable.', true)));
        } catch (\RuntimeException|\JsonException) {
            return $this->http($this->wire->badRequest(new WireError('identity_proof_unavailable', 503, 'Identity operation unavailable.', true)));
        }

        $key = null;
        try {
            $body = $this->operations->payload($slug, $call->payload());
            $account = $body['account_id'] ?? null;
            if (!Identifier::valid($account)) {
                throw IdentityProblems::forCode('validation_failed', 422);
            }
            $context = $call->context;
            $issuer = $slug === 'mint-assertion' ? config('auth_idp.wire_edge_issuer') : 'crm';
            if ($context->issuerCell !== $issuer || $context->accountId !== $account) {
                throw new WireError('identity_scope_mismatch', 403, 'Wire caller is outside the identity operation scope.');
            }
            if (!is_string($context->actorId) || !Identifier::valid($context->actorId)) {
                throw IdentityProblems::forCode('unauthenticated', 401);
            }
            $actorId = $context->actorId;
            $this->proof->verify([]);
            $accepted = Redis::connection('redis-central')->set('cp:wire:nonce:'.$context->issuerCell.':'.$context->nonce, '1', 'EX', 65, 'NX');
            if (!$accepted) {
                throw new WireError('wire_replay_detected', 409, 'Wire request nonce was already used.');
            }
            $key = in_array($slug, ['mint-assertion', 'issue-invitation'], true) ? $this->signer->prepare() : null;
            $result = $this->database->transaction(function (Connection $db) use ($call, $context, $actorId, $account, $slug, $body, $key): WireResult {
                $this->database->pin($db, $account, $actorId, $context->scopeId, $context->activeRoleId);
                $db->selectOne("SELECT pg_catalog.set_config('statement_timeout', ?, true)", [(string) $call->deadline->statementTimeoutMs()], false);
                $route = $db->table('provisioning.cp_control_routes as r')->join('provisioning.cp_accounts as a', 'a.id', '=', 'r.account_id')
                    ->where('r.account_id', $account)->whereNull('a.deleted_at')->sharedLock()
                    ->first(['r.incarnation', 'r.route_state', 'a.policy_epoch']);
                if ($route === null || $route->incarnation !== $context->incarnation || $route->route_state !== 'active') {
                    throw new WireError('invalid_tenant_binding', 403, 'Wire context does not match the active account route.');
                }
                if ((int) $route->policy_epoch !== $context->policyEpoch) {
                    throw new WireError('wire.policy_epoch_changed', 409, 'Account policy changed before command execution.', true);
                }
                if ($slug !== 'mint-assertion') {
                    $this->memberships->activeAccount($db, $actorId, $account);
                }
                if ($call->operation->mutation) {
                    $this->commands->tryLock($db, $call);
                    $replay = $this->commands->observeReplay($db, $call);
                    if ($replay !== null) {
                        $call->deadline->statementTimeoutMs();

                        return $replay;
                    }
                }
                $data = $this->operations->execute($slug, $account, $call, $body, $key);
                if ($slug === 'issue-invitation') {
                    $this->pinIssuer($db, $context, $data['invitation_id'], $body['target_role_id']);
                }
                $result = WireResult::applied((object) $data);
                if ($call->operation->mutation) {
                    // Issued credentials never enter the replay ledger. Retry returns only metadata.
                    if ($slug === 'issue-invitation') {
                        $data['token_hash'] = hash('sha256', $data['invitation_token']);
                    }
                    unset($data['token'], $data['invitation_token']);
                    $this->commands->remember($db, $call, WireResult::applied((object) $data));
                }
                if ($call->deadline->remainingMs() === 0) {
                    throw WireDeadlineBudget::exceeded();
                }

                return $result;
            });
        } catch (WireReplayRace $race) {
            $result = $race->replay;
        } catch (WireError $error) {
            $result = $this->wire->failure($error, $call->traceparent);
        } catch (DomainProblem $error) {
            $result = $this->wire->failure(new WireError($error->errorCode, $error->httpStatus(), 'Identity operation failed.'), $call->traceparent);
        } catch (QueryException $error) {
            $timeout = ($error->errorInfo[0] ?? null) === '57014';
            $result = $this->wire->failure(new WireError($timeout ? 'wire.deadline_exceeded' : 'identity_proof_unavailable',
                $timeout ? 504 : 503, 'Identity operation unavailable.', true), $call->traceparent);
        } catch (\RuntimeException) {
            $result = $this->wire->failure(new WireError('identity_proof_unavailable', 503, 'Identity operation unavailable.', true), $call->traceparent);
        } finally {
            if (is_array($key) && is_string($key['key'] ?? null)) {
                sodium_memzero($key['key']);
            }
        }

        try {
            return $this->http($this->wire->response($call, $result));
        } catch (\RuntimeException|\JsonException) {
            // A committed receipt remains replayable when the response key is unavailable.
            return $this->http($this->wire->badRequest(new WireError(
                'identity_proof_unavailable', 503, 'Identity receipt signing unavailable.', true,
            )));
        }
    }

    private function pinIssuer(Connection $db, WireContext $context, string $id, string $role): void
    {
        if ($context->issuerCell !== 'crm' || $context->scopeMode->isSystem()
            || $context->activeRoleId === null || $context->roleRevision < 1 || $context->accessEpoch < 1) {
            throw new WireError('identity_scope_mismatch', 403, 'Invitation requires an active issuer role.');
        }
        $issuer = array_intersect_key($context->claims(), array_flip(RequiresInvitationIssuerContext::ISSUER_FIELDS));
        $issuer += ['invitation_id' => $id, 'target_role_id' => $role];
        $updated = $db->table('identity.cp_identities_invitations')
            ->where(['id' => $id, 'account_id' => $context->accountId, 'company_id' => $context->scopeId,
                'role_id' => $role, 'invited_by' => $context->actorId])
            ->whereNull('issuer_context')->whereNull('accepting_identity')->whereNull('accepted_at')
            ->update(['issuer_context' => json_encode($issuer, JSON_THROW_ON_ERROR)]);
        if ($updated !== 1) {
            throw IdentityProblems::proofUnavailable();
        }
    }

    private function http(WireResponse $response): Response
    {
        return response($response->body, $response->status, $response->headers);
    }
}
