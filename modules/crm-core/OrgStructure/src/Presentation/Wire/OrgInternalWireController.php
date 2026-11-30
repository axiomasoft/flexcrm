<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Wire;

use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\OrgStructure\Application\InvitationService;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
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
        private PgConnectionResolver $connections,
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
                new WireOperation('crm-core.org.'.$name, 'POST', '/internal/v1/org/'.$slug, $mutation),
            );
        } catch (WireError $error) {
            return $this->response($this->wire->badRequest($error));
        } catch (\RuntimeException|\JsonException) {
            return $this->response($this->wire->badRequest(self::unavailable()));
        }

        try {
            if ($mutation && $call->context->issuerCell !== 'control-plane') {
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

                    return array_replace($call->context->claims(), ['issuer_cell' => 'crm-core', 'audience_cell' => 'control-plane']);
                });
                $data = $this->invitations->accept($claims, $acceptance, $call->deadline);
            } else {
                $data = $this->transactions->run(fn (): array => $this->read($call, $slug, $payload));
            }
            $result = WireResult::applied((object) $data);
        } catch (WireError $error) {
            $result = $this->wire->failure($error, $call->traceparent);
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
        $db = $this->connections->connection();
        $db->selectOne("SELECT pg_catalog.set_config('statement_timeout', ?, true)",
            [(string) min(100, $call->deadline->statementTimeoutMs())], false);
        $membership = $db->table('org.org_users')->where('id', $claims->actorId)
            ->where('status', 'active')->whereNull('deleted_at')->exists();
        if (!$membership) {
            throw new WireError('membership_revoked', 403, 'The Wire actor has no active membership.');
        }
        $epoch = $db->table('org.org_entitlement_cache')->where('id', 1)->where('account_id', $claims->accountId)->value('policy_epoch');
        if ((int) $epoch !== $claims->policyEpoch) {
            throw new WireError('authorization_changed', 409, 'Tenant policy changed before the Wire operation.', true);
        }

        return (int) $db->table('org.org_tree_meta')->where('id', 1)->value('hierarchy_epoch');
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
        $db = $this->connections->connection();
        $query = $db->table('org.org_companies')->whereNull('deleted_at');
        if ($input !== []) {
            self::exactFields($input, ['root_company_id']);
            $root = (clone $query)->where('id', OrgRequest::id($input['root_company_id']))->value('path');
            if ($root === null) {
                throw new WireError('resource_not_found', 404, 'The root company is unavailable.');
            }
            $query->whereRaw('path OPERATOR(ext.<@) CAST(? AS ext.ltree)', [$root]);
        }

        return ['companies' => $query->orderBy('path')->orderBy('id')
            ->get(['id', 'parent_company_id as parent_id', 'path as path_ltree', 'kind', 'quota_freeze_status'])
            ->map(static fn (object $row): array => [
                'id' => $row->id, 'parent_id' => $row->parent_id, 'path_ltree' => $row->path_ltree,
                'kind' => $row->kind, 'is_read_only' => $row->quota_freeze_status !== 'active',
            ])->all()];
    }

    private function context(array $input): array
    {
        self::exactFields($input, ['user_id']);
        $identity = OrgRequest::id($input['user_id']);
        $db = $this->connections->connection();
        $companies = $db->table('org.org_company_members')->where('user_id', $identity)->whereNull('deleted_at')
            ->orderBy('company_id')->pluck('company_id')->all();
        $status = $companies === [] ? null : $db->table('org.org_users')->where('id', $identity)->whereNull('deleted_at')->value('status');
        if ($status === null) {
            throw new WireError('resource_not_found', 404, 'The user is unavailable.');
        }
        $departments = $db->table('org.org_department_members as member')
            ->join('org.org_departments as dept', static fn ($join) => $join->on('dept.id', '=', 'member.department_id')
                ->on('dept.company_id', '=', 'member.company_id'))
            ->where('member.user_id', $identity)->whereIn('member.company_id', $companies)->whereNull('dept.deleted_at')
            ->orderBy('member.department_id')->get(['member.department_id', 'member.role as member_role', 'member.is_primary', 'dept.path as path_ltree']);

        return ['status' => $status, 'company_ids' => $companies,
            'department_memberships' => $departments->map(static fn (object $row): array => get_object_vars($row))->all()];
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
