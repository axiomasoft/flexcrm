<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Wire;

use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\OrgStructure\Application\InvitationService;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgDirectoryRepositoryPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgRequest;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class OrgInternalWireController
{
    public const array ROUTES = [
        'get-company-tree' => ['get_company_tree', false],
        'get-user-context' => ['get_user_org_context', false],
        'accept-invitation' => ['accept_invitation', true],
    ];

    public function __construct(
        private WireProtocol $wire,
        private ControlPlaneIdentityWireClient $client,
        private OrgTransactionPort $transactions,
        private OrgDirectoryRepositoryPort $directory,
        private CacheFactory $cache,
        private InvitationService $invitations,
    ) {}

    public function __invoke(Request $request): Response
    {
        $slug = basename($request->getPathInfo());
        [$name, $mutation] = self::ROUTES[$slug];
        try {
            $this->client->refuseInsideTransaction();
            if (strlen($request->getContent()) > 32768) {
                throw new WireError('payload_too_large', 413, 'Org Wire request exceeds its maximum size.');
            }
            $call = $this->wire->verifyRequest(
                new WireRequest($request->method(), $request->getPathInfo(), $request->headers->all(), $request->getContent()),
                new WireOperation('crm.org.'.$name, 'POST', '/internal/v1/org/'.$slug, $mutation),
            );
        } catch (WireError $error) {
            return $this->response($this->wire->badRequest($error));
        } catch (\RuntimeException|\JsonException) {
            return $this->response($this->wire->badRequest(self::unavailable()));
        }

        try {
            if ($mutation && $call->context->issuerCell !== 'central') {
                throw new WireError('identity_scope_mismatch', 403, 'Invitation acceptance requires Control Plane authority.');
            }
            $key = 'org:wire:'.$call->context->issuerCell.':'.$call->context->nonce;
            if (!$this->cache->store('central')->add($key, true, 65)) {
                throw new WireError('wire_replay_detected', 409, 'The Wire nonce was already used.');
            }
            $payload = get_object_vars($call->payload());
            if ($mutation) {
                $acceptance = $this->acceptance($payload);
                $claims = $this->transactions->run(function () use ($call): array {
                    $this->fence($call);

                    return array_replace($call->context->claims(), ['issuer_cell' => 'crm', 'audience_cell' => 'central']);
                });
                $data = $this->invitations->accept($claims, $acceptance, $call->deadline->remainingMs(...));
            } else {
                $data = $this->transactions->run(fn (): array => $this->read($call, $slug, $payload));
            }
            $result = WireResult::applied((object) $data);
        } catch (WireError $error) {
            $result = $this->wire->failure($error, $call->traceparent);
        } catch (HttpProblemException $error) {
            $result = $this->wire->failure(
                new WireError($error->errorCode, $error->status, $error->getMessage(), $error->retryable),
                $call->traceparent,
            );
        } catch (\FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgProblem) {
            $result = $this->wire->failure(new WireError('validation_failed', 422, 'Invalid Org Wire input.'), $call->traceparent);
        } catch (QueryException $error) {
            $result = $this->wire->failure(($error->errorInfo[0] ?? null) === '57014' ? WireDeadlineBudget::exceeded() : self::unavailable(),
                $call->traceparent);
        } catch (\RuntimeException) {
            $result = $this->wire->failure(self::unavailable(), $call->traceparent);
        }

        try {
            return $this->response($this->wire->response($call, $result));
        } catch (\RuntimeException|\JsonException) {
            return $this->response($this->wire->badRequest(self::unavailable()));
        }
    }

    private function fence(WireCall $call): int
    {
        $scope = $this->transactions->scope();
        $claims = $call->context;
        if ($scope->accountId !== $claims->accountId || $scope->scopeId !== $claims->companyId
            || $scope->incarnation !== $claims->incarnation || $scope->scopeMode !== $claims->companyMode
            || $scope->actorId !== $claims->actorId || $scope->activeRoleId !== $claims->activeRoleId
            || $scope->activeRoleSlug !== $claims->activeRoleSlug) {
            throw new WireError('tenant_scope_mismatch', 403, 'Wire claims do not match the verified database binding.');
        }
        $live = $this->directory->wireAuthority($claims->accountId, $claims->actorId, min(100, $call->deadline->statementTimeoutMs()));
        if (!$live['active']) {
            throw new WireError('membership_revoked', 403, 'The Wire actor has no active membership.');
        }
        if ($live['policy_epoch'] !== $claims->policyEpoch || $live['org_epoch'] !== $claims->orgEpoch) {
            throw new WireError('authorization_changed', 409, 'Tenant policy or hierarchy changed before the Wire operation.', true);
        }

        return $live['org_epoch'];
    }

    private function read(WireCall $call, string $slug, array $input): array
    {
        $epoch = $this->fence($call);
        $result = $slug === 'get-company-tree' ? $this->tree($input) : $this->context($input);
        $call->deadline->statementTimeoutMs();

        return ['org_epoch' => $epoch] + $result;
    }

    private function tree(array $input): array
    {
        $root = null;
        if ($input !== []) {
            self::exactFields($input, ['root_company_id']);
            $root = OrgRequest::id($input['root_company_id']);
        }
        $rows = $this->directory->subtree($root)
            ?? throw new WireError('resource_not_found', 404, 'The root company is unavailable.');

        return ['companies' => $rows];
    }

    private function context(array $input): array
    {
        self::exactFields($input, ['user_id']);

        return $this->directory->userContext(OrgRequest::id($input['user_id']))
            ?? throw new WireError('resource_not_found', 404, 'The user is unavailable.');
    }

    private function acceptance(array $payload): array
    {
        self::exactFields($payload, ['invitation_id', 'identity_id', 'target_role_id', 'profile']);
        foreach (['invitation_id', 'identity_id', 'target_role_id'] as $field) {
            OrgRequest::id($payload[$field]);
        }
        if (!$payload['profile'] instanceof \stdClass) {
            throw new WireError('validation_failed', 422, 'Invalid identity profile.');
        }
        $profile = get_object_vars($payload['profile']);
        self::exactFields($profile, ['full_name', 'email', 'locale', 'timezone', 'profile_version']);
        foreach (['full_name' => 200, 'email' => 254, 'locale' => 24, 'timezone' => 64] as $field => $cap) {
            if (!is_string($profile[$field]) || trim($profile[$field]) === '' || strlen($profile[$field]) > $cap) {
                throw new WireError('validation_failed', 422, 'Invalid identity profile.');
            }
        }
        if (!filter_var($profile['email'], FILTER_VALIDATE_EMAIL) || !is_int($profile['profile_version']) || $profile['profile_version'] < 1) {
            throw new WireError('validation_failed', 422, 'Invalid identity profile.');
        }
        $payload['profile'] = $profile;

        return $payload;
    }

    private static function exactFields(array $input, array $fields): void
    {
        if (count($input) !== count($fields) || array_diff($fields, array_keys($input)) !== []) {
            throw new WireError('validation_failed', 422, 'Invalid Org Wire input.');
        }
    }

    private function response(WireResponse $response): Response
    {
        return new Response($response->body, $response->status, $response->headers);
    }

    private static function unavailable(): WireError
    {
        return new WireError('org_authority_unavailable', 503, 'Tenant Org Structure authority is unavailable.', true);
    }
}
