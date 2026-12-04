<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Wire;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireKernel;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Database\WaitForLsn;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Repositories\NodeReadRepository;

final readonly class NodeBatchWireController
{
    public const string ACL_PATH = '/internal/v1/files/acl/evaluate-batch';
    public const string ACL_OPERATION = 'files.acl.evaluate_batch';
    public const string EXISTS_PATH = '/internal/v1/files/entities/exists-batch';
    public const string EXISTS_OPERATION = 'files.entities.exists_batch';

    public function __construct(
        private Container $container,
        private TenantSqlGuard $guard,
        private VaulterDatabase $database,
        private NodeReadRepository $nodes,
        private AccessResolver $access,
        private WaitForLsn $lsn,
    ) {}

    public function evaluate(Request $request): Response
    {
        return $this->handle($request, self::ACL_OPERATION, self::ACL_PATH, ['messenger', 'feed', 'crm', 'ai', 'search', 'audit', 'verticals']);
    }

    public function exists(Request $request): Response
    {
        return $this->handle($request, self::EXISTS_OPERATION, self::EXISTS_PATH, ['crm']);
    }

    /** @param list<string> $issuers */
    private function handle(Request $request, string $operation, string $path, array $issuers): Response
    {
        if (!$this->container->bound(WireKernel::class)) {
            $trace = $request->headers->get('traceparent');
            $traceId = is_string($trace) && preg_match('/\A00-([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}\z/', $trace, $m) === 1
                ? $m[1]
                : bin2hex(random_bytes(16));

            return (new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:')))
                ->toRestResponse(DocumentVaultProblems::fromCode('wire_unavailable', 503, true), $traceId, $request->getPathInfo());
        }
        $reply = $this->container->make(WireKernel::class)->handle(
            new WireRequest($request->method(), $request->getPathInfo(), $request->headers->all(), $request->getContent()),
            new WireOperation($operation, 'POST', $path, mutation: false),
            function (WireCall $call, ConnectionInterface $db) use ($request, $issuers): WireResult {
                if (!in_array($call->context->issuerCell, $issuers, true)) {
                    throw new WireError('issuer_forbidden', 403, 'The issuer cannot call this operation.');
                }
                $scope = self::scope($request, $call);
                if (!$db instanceof Connection || $db !== $this->database->connection()
                    || $db->getConfig('username') !== 'office_files_runtime') {
                    throw new WireError('wire_unavailable', 503, 'Files Wire storage is unavailable.', true);
                }

                $batch = NodeBatchRequest::fromPayload($call->payload(), $call->operation->name === self::ACL_OPERATION);

                PostgresIdentity::verify($db->getPdo(), $db->getDatabaseName(), 'office_files_runtime', restricted: true);

                return $this->guard->within($db, $scope, fn () => $this->read($request, $scope, $batch, $db));
            },
        );

        return new Response($reply->body, $reply->status, $reply->headers);
    }

    private static function scope(Request $request, WireCall $call): ScopeContext
    {
        $scope = $request->attributes->get(ScopeContext::class);
        $signed = $call->context;
        if (!$scope instanceof ScopeContext || $scope->scopeMode->isSystem()
            || $scope->accountId !== $signed->accountId || $scope->incarnation !== $signed->incarnation
            || $scope->scopeId !== $signed->companyId || $scope->scopeMode !== $signed->companyMode
            || $scope->activeRoleId !== $signed->activeRoleId || $scope->actorId !== $signed->actorId) {
            throw new WireError('invalid_tenant_binding', 403, 'A verified Files company scope is required.');
        }

        try {
            return OfficeFilesTransactionContext::forCompany($scope);
        } catch (LogicException) {
            throw new WireError('invalid_tenant_binding', 403, 'A verified Files company scope is required.');
        }
    }

    private function read(Request $request, ScopeContext $scope, NodeBatchRequest $batch, Connection $db): WireResult
    {
        $actor = $request->user();
        if ($batch->ability !== null && (!$actor instanceof Authorizable || !$actor instanceof Authenticatable
            || (string) $actor->getAuthIdentifier() !== $scope->actorId)) {
            throw new WireError('forbidden', 403, 'The signed actor must have an active Files role.');
        }

        $nodes = [];
        foreach ($batch->nodes as $id) {
            $node = $this->nodes->find($id);
            if ($node instanceof Node && $node->tenant_id === $scope->scopeId
                && $node->trashed_at === null) {
                $nodes[$id] = $node;
            }
        }
        if ($batch->ability === null) {
            return WireResult::applied((object) ['existing_ids' => array_keys($nodes)]);
        }

        try {
            $decisions = $this->access->evaluateMany($actor, $nodes);
        } catch (AuthorizationException) {
            throw new WireError('forbidden', 403, 'The signed actor must have an active Files role.');
        }
        $allowed = [];
        foreach ($decisions as $id => $decision) {
            if ($decision->allows($batch->ability)) {
                $allowed[] = $id;
            }
        }

        $lsn = $this->lsn->currentPrimaryLsn($db->getName());
        if (!is_string($lsn) || preg_match('~\A[0-9A-Fa-f]{1,8}/[0-9A-Fa-f]{1,8}\z~D', $lsn) !== 1) {
            throw new WireError('acl_watermark_unavailable', 503, 'The Files ACL watermark is unavailable.', true);
        }

        return WireResult::applied((object) ['allowed_ids' => $allowed, 'acl_lsn' => $lsn]);
    }
}
