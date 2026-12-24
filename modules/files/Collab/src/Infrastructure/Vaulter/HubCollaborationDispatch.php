<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Files\FilesHttpTenantResolver;
use FlexCrm\Modules\Collab\Application\Webhook\Actions\RunFencedHubRequestAction;
use FlexCrm\Modules\Collab\Domain\Collaboration\DocumentDriveRepository;
use FlexCrm\Modules\Collab\Domain\Revocation\FourVector;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\Collab\Domain\Revocation\StalePermissionVersion;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Collaboration\CollaborationHub;
use Vaulter\Collaboration\Drain\DrainState;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubAppendController;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubAuthenticateController;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubCheckpointController;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubCommandController;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubCompactionLeaseController;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubLoadController;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubRenewController;
use Vaulter\Collaboration\Http\Middleware\ResolveCollaborationCall;
use Vaulter\Collaboration\Http\Support\HubProtocol;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;

final readonly class HubCollaborationDispatch
{
    public const string DRAIN_CHECKED = self::class.'.drain_checked';

    public function __construct(
        private Container $container,
        private FilesRoomCredentials $credentials,
        private RunFencedHubRequestAction $fence,
        private DrainState $drain,
        private DocumentDriveRepository $documents,
        private CollaborationHub $hub,
    ) {}

    public function execute(Request $request, string $operation): JsonResponse
    {
        if ($operation === 'commands.next' && !$request->has('document_id')) {
            return HubProtocol::mark(new JsonResponse(['targets' => []]));
        }
        if ($operation === 'compaction.lease') {
            return $this->leaseCompaction($request);
        }
        $hasBearer = is_string($request->bearerToken()) && $request->bearerToken() !== '';
        if ($operation === 'checkpoint' && !$hasBearer) {
            return $this->publishHubCheckpoint($request);
        }
        if (!$hasBearer && in_array($operation, ['ownership.acquire', 'ownership.renew', 'commands.next', 'commands.settle', 'branches.recover'], true)) {
            return $this->runHubOwnerCall($request, $operation);
        }

        $room = $this->credentials->verify($request->bearerToken());
        $controller = match ($operation) {
            'authenticate' => HubAuthenticateController::class,
            'load' => HubLoadController::class,
            'renew' => HubRenewController::class,
            'append' => HubAppendController::class,
            'checkpoint' => HubCheckpointController::class,
            'ownership.acquire', 'ownership.renew', 'commands.next', 'commands.settle', 'branches.recover' => HubCommandController::class,
            default => abort(403),
        };
        $command = $controller === HubCommandController::class || $controller === HubCheckpointController::class;
        $writes = $operation === 'append' || $command;
        $this->assertRequestFence($request, $room, $command, $operation);

        if ($writes) {
            $this->drain->assertAccepting();
        }
        $request->attributes->set(self::DRAIN_CHECKED, $writes);
        $request->attributes->set(ResolveCollaborationCall::ATTRIBUTE, $room->call);
        try {
            $response = $this->fence->execute($room, $writes, function () use ($request, $room, $operation, $controller, $command): JsonResponse {
                if ($command && !$this->hub->open($room->call, $room->call->room)->writable) {
                    throw new AccessDeniedHttpException();
                }
                if ($operation === 'commands.settle' && $request->input('kind') !== 'seed') {
                    $this->requireCommandOwner($request, $room);
                }
                $response = $this->container->make($controller)($request);
                $data = $response->getData(true);
                if ($response->isSuccessful() && $operation === 'append' && $request->has('edit_ranges')) {
                    DocumentEditHistory::append(
                        $this->container->make(DatabaseManager::class)->connection('pgsql'),
                        $room->scope->scopeId, $room->call->ref->nodeId, $room->call->ref->epoch,
                        $room->scope->actorId, $request, $data,
                    );
                }
                if ($response->isSuccessful() && $operation === 'checkpoint') {
                    DocumentEditHistory::checkpoint($this->container->make(DatabaseManager::class)->connection('pgsql'), $room->scope->scopeId, $request, $data);
                }
                if ($operation === 'authenticate' && ($data['allowed'] ?? false) && ($data['profile'] ?? null) !== 'strict') {
                    throw new AccessDeniedHttpException('A strict collaboration room is required.');
                }
                if ($operation === 'renew' && is_string($data['token'] ?? null)) {
                    $data['token'] = $this->credentials->bindScope($data['token'], $room->scope);
                    $response->setData($data);
                }

                return $response;
            });
        } finally {
            $request->attributes->remove(self::DRAIN_CHECKED);
        }

        if ($operation === 'append' && $response->isSuccessful()) {
            $this->rememberPending($room);
        }
        if ($operation === 'load' && $response->isSuccessful()) {
            $data = $response->getData(true);
            $this->rememberJournal($room, is_array($data) && is_string($data['document_id'] ?? null) ? $data['document_id'] : null);
        }

        return $response;
    }

    private function rememberJournal(FilesRoomCredential $room, ?string $documentId): void
    {
        $deployed = FilesHttpTenantResolver::deployedBinding($this->container);
        $company = $room->scope->scopeId;
        if (!self::hasCompleteDeployedBinding($deployed) || !PermissionScope::isUuid($company)) {
            return;
        }
        $cache = $this->container->make(CacheFactory::class)->store('central');
        $binding = [
            'account' => $deployed->accountId,
            'incarnation' => $deployed->incarnation,
            'resource' => $deployed->resourceRef,
            'recovery' => $deployed->recoveryGeneration,
            'company' => $company,
            'node' => $room->call->ref->nodeId,
            'document_id' => $documentId,
            'generation' => $room->call->ref->epoch,
        ];
        $cache->put(self::journalKey($deployed, $room->call->ref->nodeId), $binding, 3600);
        if ($documentId !== null && $documentId !== '') {
            $cache->put(self::journalKey($deployed, $documentId), $binding, 3600);
        }
    }

    private function runHubOwnerCall(Request $request, string $operation): JsonResponse
    {
        $deployed = FilesHttpTenantResolver::deployedBinding($this->container);
        abort_if(!self::hasCompleteDeployedBinding($deployed), 403);
        $target = $request->input('document_id');
        abort_if(!is_string($target) || !PermissionScope::isUuid($target), 403);
        $cache = $this->container->make(CacheFactory::class)->store('central');
        $binding = $cache->get(self::journalKey($deployed, $target));
        abort_if(
            !is_array($binding)
            || ($binding['account'] ?? null) !== $deployed->accountId
            || ($binding['incarnation'] ?? null) !== $deployed->incarnation
            || ($binding['resource'] ?? null) !== $deployed->resourceRef
            || ($binding['recovery'] ?? null) !== $deployed->recoveryGeneration
            || (($binding['node'] ?? null) !== $target && ($binding['document_id'] ?? null) !== $target)
            || !PermissionScope::isUuid($binding['company'] ?? null),
            403,
        );
        $company = $binding['company'];
        $scope = self::backgroundScope($deployed, $company);
        $transaction = $this->container->make(OfficeFilesTransactionContext::class);
        $db = $this->container->make(DatabaseManager::class)->connection('pgsql');
        if ($operation === 'commands.settle') {
            $sqlGuard = $this->container->make(StateMachineSqlGuard::class);

            return $transaction->run(
                $db,
                $scope,
                fn (Connection $scoped): JsonResponse => $sqlGuard->runGuarded(
                    'vaulter.document.commands.settle',
                    ['v_collaboration_commands'],
                    fn (): JsonResponse => $this->container->make(HubCommandController::class)($request),
                    $scoped,
                ),
            );
        }

        return $transaction->run(
            $db,
            $scope,
            fn (): JsonResponse => $this->container->make(HubCommandController::class)($request),
        );
    }

    private static function hasCompleteDeployedBinding(?\FlexChassis\Runtime\Tenancy\CellTenantBinding $deployed): bool
    {
        return $deployed !== null
            && $deployed->accountId !== ''
            && $deployed->incarnation !== ''
            && $deployed->resourceRef !== ''
            && $deployed->recoveryGeneration !== '';
    }

    private static function journalKey(\FlexChassis\Runtime\Tenancy\CellTenantBinding $deployed, string $id): string
    {
        return 'files:collab:journal:'.hash('sha256', json_encode([
            $deployed->accountId,
            $deployed->incarnation,
            $deployed->resourceRef,
            $deployed->recoveryGeneration,
            $id,
        ], JSON_THROW_ON_ERROR));
    }

    private function rememberPending(FilesRoomCredential $room): void
    {
        $deployed = FilesHttpTenantResolver::deployedBinding($this->container);
        $company = $room->scope->scopeId;
        if ($deployed === null || $company === null) {
            return;
        }
        $node = $room->call->ref->nodeId;
        $member = $company.':'.$node;
        $hintKey = self::hintKey($deployed->accountId, $deployed->incarnation, $company, $node);
        $cache = $this->container->make(CacheFactory::class)->store('central');
        $cache->put($hintKey, [
            'account' => $deployed->accountId,
            'incarnation' => $deployed->incarnation,
            'resource' => $deployed->resourceRef,
            'recovery' => $deployed->recoveryGeneration,
            'company' => $company,
            'node' => $node,
        ], 3600);
        $this->container->make(RedisFactory::class)->connection('central')
            ->zadd(self::queueKey($deployed->accountId, $deployed->incarnation), time(), $member);
    }

    private function leaseCompaction(Request $request): JsonResponse
    {
        $deployed = FilesHttpTenantResolver::deployedBinding($this->container);
        abort_if($deployed === null, 403);
        $redis = $this->container->make(RedisFactory::class)->connection('central');
        $cache = $this->container->make(CacheFactory::class)->store('central');
        $queueKey = self::queueKey($deployed->accountId, $deployed->incarnation);
        $due = $redis->zrangebyscore($queueKey, '-inf', (string) time(), ['limit' => [0, 10]]);
        if (!is_array($due) || $due === []) {
            return HubProtocol::mark(new JsonResponse([]));
        }

        $companies = [];
        $membersByCompany = [];
        foreach ($due as $member) {
            if (!is_string($member)) {
                continue;
            }
            $redis->zrem($queueKey, $member);
            $parts = explode(':', $member, 2);
            if (count($parts) !== 2 || !PermissionScope::isUuid($parts[0]) || !PermissionScope::isUuid($parts[1])) {
                continue;
            }
            [$company, $node] = $parts;
            $hint = $cache->get(self::hintKey($deployed->accountId, $deployed->incarnation, $company, $node));
            if (!is_array($hint)
                || ($hint['account'] ?? null) !== $deployed->accountId
                || ($hint['incarnation'] ?? null) !== $deployed->incarnation
                || ($hint['resource'] ?? null) !== $deployed->resourceRef
                || ($hint['recovery'] ?? null) !== $deployed->recoveryGeneration
                || ($hint['company'] ?? null) !== $company
                || ($hint['node'] ?? null) !== $node) {
                continue;
            }
            $companies[$company] = true;
            $membersByCompany[$company][] = $member;
        }

        if ($companies === []) {
            return HubProtocol::mark(new JsonResponse([]));
        }

        $transaction = $this->container->make(OfficeFilesTransactionContext::class);
        $db = $this->container->make(DatabaseManager::class)->connection('pgsql');
        $leases = [];
        foreach (array_keys($companies) as $company) {
            $scope = self::backgroundScope($deployed, $company);
            try {
                $response = $transaction->run(
                    $db,
                    $scope,
                    fn (): JsonResponse => $this->container->make(HubCompactionLeaseController::class)($request),
                );
            } catch (PermissionDeniedException|NodeNotFoundException|AccessDeniedHttpException|NotFoundHttpException) {
                foreach ($membersByCompany[$company] as $member) {
                    [, $node] = explode(':', $member, 2);
                    $cache->forget(self::hintKey($deployed->accountId, $deployed->incarnation, $company, $node));
                }
                continue;
            } catch (HttpException $error) {
                if (in_array($error->getStatusCode(), [403, 404], true)) {
                    foreach ($membersByCompany[$company] as $member) {
                        [, $node] = explode(':', $member, 2);
                        $cache->forget(self::hintKey($deployed->accountId, $deployed->incarnation, $company, $node));
                    }
                    continue;
                }
                throw $error;
            }

            $items = $response->isSuccessful() ? $response->getData(true) : [];
            if (!is_array($items) || $items === []) {
                foreach ($membersByCompany[$company] as $member) {
                    $redis->zadd($queueKey, time() + 1, $member);
                }
                continue;
            }

            foreach ($items as $lease) {
                if (!is_array($lease) || !is_string($lease['lease_token'] ?? null) || !is_string($lease['document'] ?? null)) {
                    continue;
                }
                $expires = is_string($lease['lease_expires_at'] ?? null) ? strtotime($lease['lease_expires_at']) : false;
                $ttl = $expires === false ? 60 : min(120, max(10, $expires - time()));
                $cache->put(self::leaseKey($lease['lease_token']), [
                    'account' => $deployed->accountId,
                    'incarnation' => $deployed->incarnation,
                    'resource' => $deployed->resourceRef,
                    'recovery' => $deployed->recoveryGeneration,
                    'company' => $company,
                    'node' => $lease['document'],
                    'generation' => $lease['generation'] ?? null,
                ], $ttl);
                $leases[] = $lease;
            }
        }

        return HubProtocol::mark(new JsonResponse($leases));
    }

    private function publishHubCheckpoint(Request $request): JsonResponse
    {
        $deployed = FilesHttpTenantResolver::deployedBinding($this->container);
        abort_if($deployed === null, 403);
        $token = $request->input('lease_token');
        abort_if(!is_string($token) || $token === '', 403);
        $cache = $this->container->make(CacheFactory::class)->store('central');
        $cacheKey = self::leaseKey($token);
        $lease = $cache->get($cacheKey);
        abort_if(
            !is_array($lease)
            || ($lease['account'] ?? null) !== $deployed->accountId
            || ($lease['incarnation'] ?? null) !== $deployed->incarnation
            || ($lease['resource'] ?? null) !== $deployed->resourceRef
            || ($lease['recovery'] ?? null) !== $deployed->recoveryGeneration
            || ($lease['node'] ?? null) !== $request->input('document')
            || ($lease['generation'] ?? null) !== $request->input('generation')
            || !PermissionScope::isUuid($lease['company'] ?? null),
            403,
        );

        $company = $lease['company'];
        $scope = self::backgroundScope($deployed, $company);
        $transaction = $this->container->make(OfficeFilesTransactionContext::class);
        $db = $this->container->make(DatabaseManager::class)->connection('pgsql');
        $sqlGuard = $this->container->make(StateMachineSqlGuard::class);
        $response = $transaction->run(
            $db,
            $scope,
            fn (Connection $scoped): JsonResponse => $sqlGuard->runGuarded(
                'vaulter.document.checkpoint',
                ['v_collaboration_commands'],
                function () use ($request, $scoped, $company): JsonResponse {
                    $result = $this->container->make(HubCheckpointController::class)($request);
                    if ($result->isSuccessful()) {
                        DocumentEditHistory::checkpoint($scoped, $company, $request, $result->getData(true));
                    }

                    return $result;
                },
                $scoped,
            ),
        );

        if ($response->isSuccessful()) {
            $cache->forget($cacheKey);
            $data = $response->getData(true);
            $node = $lease['node'];
            if (is_array($data) && ($data['marker_cleared'] ?? false) === true) {
                $cache->forget(self::hintKey($deployed->accountId, $deployed->incarnation, $company, $node));
                $this->container->make(RedisFactory::class)->connection('central')
                    ->zrem(self::queueKey($deployed->accountId, $deployed->incarnation), $company.':'.$node);
            }
        }

        return $response;
    }

    private static function backgroundScope(\FlexChassis\Runtime\Tenancy\CellTenantBinding $deployed, string $company): ScopeContext
    {
        return new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: $deployed->accountId,
            incarnation: $deployed->incarnation,
            scopeId: $company,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$company],
            actorId: null,
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['files', 'ext']),
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation($deployed->resourceRef, $deployed->incarnation, $deployed->recoveryGeneration),
            statementTimeoutMs: 5000,
        );
    }

    private static function queueKey(string $accountId, string $incarnation): string
    {
        return 'files:collab:pending:'.$accountId.':'.$incarnation;
    }

    private static function hintKey(string $accountId, string $incarnation, string $company, string $node): string
    {
        return 'files:collab:pending:hint:'.$accountId.':'.$incarnation.':'.$company.':'.$node;
    }

    private static function leaseKey(string $leaseToken): string
    {
        return 'files:collab:lease:'.hash('sha256', $leaseToken);
    }

    private function assertRequestFence(Request $request, FilesRoomCredential $room, bool $command, string $operation): void
    {
        $call = $room->call;
        $documentKey = $operation === 'checkpoint' ? 'document' : 'document_id';
        if ($command && ($request->input($documentKey) !== $call->ref->nodeId
            || $request->input('generation') !== $call->ref->epoch)) {
            throw new AccessDeniedHttpException('The operation must match the admitted room.');
        }
        try {
            if ($command && !$request->hasAny(['pv', 'expected_pv'])) {
                throw new InvalidArgumentException('A signed room command fence is required.');
            }
            foreach (['pv', 'expected_pv'] as $name) {
                if ($request->has($name)) {
                    $this->assertMatchesToken($room, $request->input($name));
                }
            }
            $header = $request->headers->get('X-Vaulter-Permissions-Version');
            if ($header !== null) {
                $this->assertMatchesToken($room, json_decode($header, true, flags: JSON_THROW_ON_ERROR));
            }
        } catch (InvalidArgumentException|JsonException) {
            throw ValidationException::withMessages(['pv' => ['A complete signed permission vector is required.']]);
        }
        $request->merge(['pv' => $room->version->toArray()]);
    }

    private function assertMatchesToken(FilesRoomCredential $room, mixed $claim): void
    {
        if (FourVector::fromClaim($claim)->toArray() !== $room->version->toArray()) {
            throw new StalePermissionVersion('STALE_PERMISSION_VERSION');
        }
    }

    private function requireCommandOwner(Request $request, FilesRoomCredential $room): void
    {
        $id = $request->input('id');
        if (!PermissionScope::isUuid($id) || !$this->documents->commandBelongsTo(
            $room->call->tenant, $id, $room->call->ref->nodeId, $room->call->ref->epoch,
            $room->scope->actorId, 'org_user',
        )) {
            throw new AccessDeniedHttpException('The command does not belong to the admitted room principal.');
        }
    }
}
