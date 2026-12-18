<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Wire;

use App\Tenancy\OrgScopeExtensionDecoder;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Organization\Application\InvitationService;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryRepository;
use FlexCrm\Modules\Organization\Contracts\OrgMutationPolicy;
use FlexCrm\Modules\Organization\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRequest;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Throwable;

final readonly class OrgInternalWireController
{
    private const string ACCEPT_PATH = '/internal/v1/org/accept-invitation';
    private const string RECIPIENT_PATH = '/internal/v1/org/get-user-context';

    public const array ROUTES = [
        'get-company-tree' => ['get_company_tree', false],
        'get-user-context' => ['get_user_org_context', false],
        'accept-invitation' => ['accept_invitation', true],
    ];

    public function __construct(
        private WireProtocol $wire,
        private ControlPlaneIdentityWireClient $client,
        private OrgTransaction $transactions,
        private OrgDirectoryRepository $directory,
        private CacheFactory $cache,
        private InvitationService $invitations,
        private ScopedDatabasePort $database,
        private OrgMutationPolicy $authority,
    ) {}

    public static function acceptsInvitation(Request $request): bool
    {
        return $request->getRealMethod() === 'POST' && $request->isMethod('POST')
            && $request->getPathInfo() === self::ACCEPT_PATH && $request->getRequestUri() === self::ACCEPT_PATH;
    }

    public static function acceptsRecipient(Request $request): bool
    {
        return $request->getRealMethod() === 'POST' && $request->isMethod('POST')
            && $request->getPathInfo() === self::RECIPIENT_PATH && $request->getRequestUri() === self::RECIPIENT_PATH;
    }

    public function admit(Request $request): Selection
    {
        $call = null;
        try {
            $recipient = self::acceptsRecipient($request);
            if (!$recipient && !self::acceptsInvitation($request)) {
                throw new WireError('invalid_route', 404, 'Unknown Org operation.');
            }
            $call = $this->verify($request, $recipient ? 'get-user-context' : 'accept-invitation');
            $context = $call->context;
            if ($recipient) {
                if ($context->issuerCell !== 'messenger' || $context->audienceCell !== 'crm'
                    || $context->scopeMode !== ScopeMode::Scoped || $context->roleRevision < 1 || $context->accessEpoch < 1) {
                    throw new WireError('identity_scope_mismatch', 403, 'Recipient lookup requires scoped Messenger authority.');
                }
            } elseif ($context->issuerCell !== 'central' || $context->audienceCell !== 'crm' || $context->scopeMode->isSystem()
                || $context->roleRevision < 1 || $context->accessEpoch < 1) {
                throw new WireError('identity_scope_mismatch', 403, 'Invitation acceptance requires Control Plane authority.');
            }
            $record = $this->cache->store('central')->get('tenant-route:v1:'.$context->accountId);
            if (!is_array($record) || ($record['state'] ?? null) !== 'active' || !is_array($record['signed_route'] ?? null)
                || !is_string($record['resource_ref'] ?? null) || !is_string($record['route_revision'] ?? null)) {
                throw self::unavailable();
            }
            if (($record['incarnation'] ?? null) !== $context->incarnation) {
                throw new WireError('tenant_scope_mismatch', 403, 'The invitation belongs to another tenant incarnation.');
            }
            $scope = new ExtensionRef(OrgScopeExtensionDecoder::TYPE, OrgScopeExtensionDecoder::VERSION, true, [
                'companyId' => $context->scopeId, 'companyMode' => $context->scopeMode->value,
                'activeRoleId' => $context->activeRoleId, 'activeRoleSlug' => $context->activeRoleSlug,
                'orgEpoch' => (string) $context->orgEpoch, 'actorId' => $context->actorId,
            ]);
            $selection = Selection::tenant(
                new IsolationIdentity('account', $context->accountId),
                new ProfileRef('laravel-pg-database', 1),
                [$scope],
                new BindingExpectation($record['resource_ref'], $context->incarnation, $record['route_revision']),
            );
            $request->attributes->set(WireCall::class, $call);

            return $selection;
        } catch (Throwable $failure) {
            $error = $failure instanceof WireError ? $failure : self::unavailable();
            try {
                $response = $call !== null ? $this->wire->response($call, $this->wire->failure($error, $call->traceparent))
                    : (self::acceptsRecipient($request) ? $this->wire->rejectRequest($this->wireRequest($request), $error)
                        : $this->wire->badRequest($error));
            } catch (Throwable) {
                $response = $this->wire->badRequest(self::unavailable());
            }
            throw new HttpResponseException($this->response($response));
        }
    }

    private function verify(Request $request, string $slug): WireCall
    {
        [$name, $mutation] = self::ROUTES[$slug];
        $this->client->refuseInsideTransaction();
        if (strlen($request->getContent()) > 32768) {
            throw new WireError('payload_too_large', 413, 'Org Wire request exceeds its maximum size.');
        }

        return $this->wire->verifyRequest(
            $this->wireRequest($request),
            new WireOperation('crm.org.'.$name, 'POST', '/internal/v1/org/'.$slug, $mutation),
        );
    }

    private function wireRequest(Request $request): WireRequest
    {
        return new WireRequest($request->method(), $request->getPathInfo(), $request->headers->all(), $request->getContent());
    }

    public function __invoke(Request $request): Response
    {
        $slug = basename($request->getPathInfo());
        $mutation = self::ROUTES[$slug][1];
        $recipient = $slug === 'get-user-context';
        try {
            if ($mutation) {
                $this->client->refuseInsideTransaction();
                $call = $request->attributes->get(WireCall::class);
                if (!self::acceptsInvitation($request) || !$call instanceof WireCall || $call->operation->name !== 'crm.org.accept_invitation') {
                    throw new WireError('identity_scope_mismatch', 403, 'Invitation admission is required.');
                }
            } elseif ($recipient) {
                $this->client->refuseInsideTransaction();
                $call = $request->attributes->get(WireCall::class);
                if (!self::acceptsRecipient($request) || !$call instanceof WireCall
                    || $call->operation->name !== 'crm.org.get_user_org_context' || $call->operation->mutation
                    || $call->context->issuerCell !== 'messenger' || $call->context->audienceCell !== 'crm') {
                    throw new WireError('identity_scope_mismatch', 403, 'Recipient admission is required.');
                }
            } else {
                $call = $this->verify($request, $slug);
            }
        } catch (WireError $error) {
            return $this->response($this->wire->badRequest($error));
        } catch (\RuntimeException|\JsonException) {
            return $this->response($this->wire->badRequest(self::unavailable()));
        }

        try {
            $key = 'org:wire:'.$call->context->issuerCell.':'.$call->context->nonce;
            // Recipient read admission already claimed the nonce in WireProtocol.
            if (!$recipient && !$this->cache->store('central')->add($key, true, 65)) {
                throw new WireError('wire_replay_detected', 409, 'The Wire nonce was already used.');
            }
            $payload = get_object_vars($call->payload());
            if ($mutation) {
                $acceptance = $this->acceptance($payload);
                $claims = $this->transactions->run(function () use ($call): array {
                    $this->fence($call);

                    // The outgoing operation must use its own transport metadata, including on compensation.
                    return array_replace($call->context->claims(), [
                        'issuer_cell' => 'crm', 'audience_cell' => 'central',
                        'issued_at_unix_ms' => 0, 'nonce' => str_repeat('0', 32), 'hop_count' => 0,
                    ]);
                });
                $data = $this->invitations->accept($claims, $acceptance, $call->deadline->remainingMs(...));
            } elseif ($recipient) {
                $data = $this->transactions->run(fn (): array => $this->recipient($call, $payload));
            } else {
                $data = $this->transactions->run(fn (): array => $this->read($call, $slug, $payload));
            }
            $result = WireResult::applied((object) $data);
        } catch (WireError $error) {
            $result = $this->wire->failure($error, $call->traceparent);
        } catch (DomainProblem $error) {
            $result = $this->wire->failure(
                new WireError($error->errorCode, $error->httpStatus(), $error->getMessage(), $error->isRetryable()),
                $call->traceparent,
            );
        } catch (QueryException $error) {
            $failure = match ($error->errorInfo[0] ?? null) {
                '57014' => WireDeadlineBudget::exceeded(),
                '55P03' => new WireError('command_in_progress', 409, 'The invitation is being updated.', true, 1),
                default => self::unavailable(),
            };
            $result = $this->wire->failure($failure, $call->traceparent);
        } catch (\RuntimeException) {
            $result = $this->wire->failure(self::unavailable(), $call->traceparent);
        }

        try {
            return $this->response($this->wire->response($call, $result));
        } catch (\RuntimeException|\JsonException) {
            return $this->response($this->wire->badRequest(self::unavailable()));
        }
    }

    private function recipient(WireCall $call, array $input): array
    {
        self::exactFields($input, ['user_id']);
        $recipient = OrgRequest::id($input['user_id']);
        $scope = $this->transactions->scope();
        $claims = $call->context;
        if ($scope->binding === null || $scope->scopeMode !== ScopeMode::Scoped || $claims->scopeMode !== ScopeMode::Scoped
            || $scope->accountId !== $claims->accountId || $scope->scopeId !== $claims->scopeId
            || $scope->incarnation !== $claims->incarnation || $scope->actorId !== $claims->actorId
            || $scope->activeRoleId !== $claims->activeRoleId || $scope->activeRoleSlug !== $claims->activeRoleSlug) {
            throw new WireError('tenant_scope_mismatch', 403, 'Recipient authority does not match the verified tenant binding.');
        }
        $db = $this->database->connection();
        $db->scalar("SELECT pg_catalog.set_config('statement_timeout', ?, true)",
            [(string) $call->deadline->statementTimeoutMs()], false);
        // The Messenger admission has already checked the browser session. Reuse the local
        // role/assignment and access-epoch fence without any invitation mutation.
        $this->authority->assertMutationAllowed($claims->accountId, $claims->scopeId, $claims->actorId,
            $claims->activeRoleId, $claims->accessEpoch, $claims->roleRevision, sessionEpoch: 0);
        $actor = $db->selectOne(<<<'SQL'
            SELECT greatest(f.org_scope_epoch, h.hierarchy_epoch) AS org_epoch, e.policy_epoch
              FROM org.org_company_members m
              JOIN org.org_companies c ON c.id = m.company_id
              JOIN org.org_users u ON u.id = m.user_id
              JOIN access.acc_epoch_fence f ON f.company_id = m.company_id AND f.principal_id = m.user_id
                AND f.principal_type = 'user'
              JOIN org.org_tree_meta h ON h.id = 1
              JOIN org.org_entitlement_cache e ON e.id = 1 AND e.account_id = ?
             WHERE m.company_id = ? AND m.user_id = ? AND m.deleted_at IS NULL AND c.deleted_at IS NULL
               AND u.status = 'active' AND u.deleted_at IS NULL AND u.seat_state <> 'deactivated'
               AND e.expires_at > pg_catalog.statement_timestamp()
            FOR SHARE OF m, c, u NOWAIT
            SQL, [$claims->accountId, $claims->scopeId, $claims->actorId], false);
        if ($actor === null) {
            throw new WireError('membership_revoked', 403, 'The Wire actor has no active company authority.');
        }
        if ((int) $actor->org_epoch !== $claims->orgEpoch || (int) $actor->policy_epoch !== $claims->policyEpoch) {
            throw new WireError('authorization_changed', 409, 'Tenant policy or organization changed before the lookup.', true);
        }
        // A recipient's user row is read-only under the runtime's self-update RLS policy.
        // Lock its company membership without needing permission to update another user.
        $target = $db->selectOne(<<<'SQL'
            SELECT 1 FROM org.org_company_members m JOIN org.org_users u ON u.id = m.user_id
             WHERE m.company_id = ? AND m.user_id = ? AND m.deleted_at IS NULL
               AND u.status = 'active' AND u.deleted_at IS NULL AND u.seat_state <> 'deactivated'
            FOR SHARE OF m NOWAIT
            SQL, [$claims->scopeId, $recipient], false);
        if ($target === null) {
            throw new WireError('resource_not_found', 404, 'The user is unavailable.');
        }
        $result = $this->context($input);
        if (!in_array($claims->scopeId, $result['company_ids'], true) || $result['status'] !== 'active') {
            throw new WireError('resource_not_found', 404, 'The user is unavailable.');
        }
        $call->deadline->statementTimeoutMs();

        return ['org_epoch' => $claims->orgEpoch] + $result;
    }

    private function fence(WireCall $call): int
    {
        $scope = $this->transactions->scope();
        $claims = $call->context;
        if ($scope->accountId !== $claims->accountId || $scope->scopeId !== $claims->scopeId
            || $scope->incarnation !== $claims->incarnation || $scope->scopeMode !== $claims->scopeMode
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
            if (!is_string($profile[$field]) || trim($profile[$field]) === ''
                || ($field === 'full_name' ? mb_strlen($profile[$field], 'UTF-8') : strlen($profile[$field])) > $cap) {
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
