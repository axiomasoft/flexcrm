<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Wire;

use Closure;
use CurlHandle;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgSubjectDirectory;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesWireReceiver;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\ProjectDriveProfile;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\VaultTransaction;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;
use Vaulter\Drive\Access\ValueObjects\AccessScope;

/** Each publication obtains its own Projects decision outside both Files transactions. */
final class ReadProjectWriteScopeClient
{
    private const string PATH = '/internal/v1/projects/read-write-scope';
    private const string ACTION = 'project.drive.write';
    private ?Closure $activeGrant = null;
    private bool $activeWrite = false;
    private bool $activeCreatePreview = false;

    public function __construct(
        private readonly Application $app,
        private readonly DatabaseManager $database,
        private readonly VaultTransaction $transaction,
        private readonly PgSubjectDirectory $subjects,
        private readonly TenantSqlGuard $guard,
        private readonly ?WireTransportInterface $transport = null,
    ) {}

    public function upload(ScopeContext $scope, string $upload, Closure $publish): mixed
    {
        return $this->publish($scope, null, $upload, null, $publish);
    }

    public function startUpload(ScopeContext $scope, string $drive, ?string $node, Closure $publish): mixed
    {
        return $this->publish($scope, $drive, null, $node, $publish);
    }

    public function room(ScopeContext $scope, string $drive, string $node, Closure $publish): mixed
    {
        return $this->publish($scope, $drive, null, $node, $publish);
    }

    public function read(ScopeContext $scope, string $drive, Closure $read, bool $previewCreate = false): mixed
    {
        return $this->publish($scope, $drive, null, null, $read, write: false, previewCreate: $previewCreate);
    }

    public function admitsWrite(Authorizable $actor, AccessScope $access): bool
    {
        return $this->activeWrite && $this->admits($actor, $access);
    }

    public function admitsCreatePreview(Authorizable $actor, AccessScope $access): bool
    {
        return $this->activeCreatePreview && $actor instanceof FilesDrivePrincipal
            && $actor->mayProjectCreate() && $this->admits($actor, $access);
    }

    public function admitsInspectorPreview(Authorizable $actor, AccessScope $access): bool
    {
        return $this->activeCreatePreview && $actor instanceof FilesDrivePrincipal
            && $actor->hasInspectorWriteHints() && $this->admits($actor, $access);
    }

    public function admits(Authorizable $actor, AccessScope $access): bool
    {
        return $this->currentActor($actor, $access);
    }

    public function admittedActor(Authorizable $actor): ?string
    {
        if (!$this->currentActor($actor, null)) {
            return null;
        }

        return (string) $actor->getAuthIdentifier();
    }

    private function currentActor(Authorizable $actor, ?AccessScope $access): bool
    {
        if ($this->activeGrant === null || !($this->activeGrant)($actor, $access)) {
            return false;
        }
        if ($actor instanceof FilesDrivePrincipal) {
            $actor->assertCurrent($this->database->connection('pgsql'));
        }

        return true;
    }

    private function publish(ScopeContext $scope, ?string $drive, ?string $upload, ?string $node, Closure $publish, bool $write = true, bool $previewCreate = false): mixed
    {
        $db = $this->database->connection('pgsql');
        $budget = WireDeadlineBudget::start(min(3000, $scope->statementTimeoutMs ?? 3000));
        $read = static function (Connection $db, bool $lock, bool $exclusive = false) use ($scope, $drive, $upload): object {
            $id = $drive;
            if ($upload !== null) {
                $uploads = $db->table('files.v_upload_sessions')->where('tenant_id', $scope->scopeId)->where('upload_id', $upload);
                $id = ($lock ? $uploads->lock('for update nowait') : $uploads)->value('drive_id');
            }
            $drives = $db->table('files.v_drives')->where('tenant_id', $scope->scopeId)->where('id', $id);

            return ($lock ? $drives->lock($exclusive ? 'for update nowait' : 'for share nowait') : $drives)
                ->first(['id', 'owner_id', 'owner_type', 'profile', 'status', 'acl_sync_epoch', 'version', 'root_node_id'])
                ?? throw new AccessDeniedHttpException();
        };
        $before = $this->transaction->run($db, $scope, static fn (Connection $db) => $read($db, false));
        $project = $before->owner_type === ProjectDriveProfile::OWNER;
        $canCreatePreview = false;
        if ($project) {
            if ($before->profile !== ProjectDriveProfile::PROFILE || $before->status !== 'active' || !$before->root_node_id
                || $scope->scopeMode !== ScopeMode::Scoped || $scope->visibleScopeIds !== [$scope->scopeId]
                || !$scope->verifyBinding || $scope->binding === null || $scope->activeRoleSlug === null) {
                throw new AccessDeniedHttpException();
            }
            $decision = $this->requireDecision($scope, $before, $budget, $write);
            if (!$write && $previewCreate) {
                try {
                    $writeDecision = $this->requireDecision($scope, $before, $budget, true);
                    $canCreatePreview = $writeDecision->aclEpoch === $decision->aclEpoch
                        && $writeDecision->projectVersion === $decision->projectVersion;
                } catch (AccessDeniedHttpException) {
                    // A read decision is not a write decision.
                }
            }
        }

        return $this->transaction->run($db, $scope, function (Connection $db) use ($read, $before, $project, $scope, $budget, $publish, $node, $write, $canCreatePreview): mixed {
            $current = $read($db, true, $write && $project);
            if ($before != $current) {
                throw new AccessDeniedHttpException();
            }
            if (!$project) {
                return $publish($db);
            }
            $this->subjects->requireActiveRole($db, $scope);
            // The local node grant is a second limit. TUS also runs Vaulter's exact node/parent checks.
            $grant = $db->table('files.v_node_ancestors as a')
                ->join('files.v_node_grants as g', 'g.node_id', '=', 'a.ancestor_id')
                ->join('files.v_nodes as n', 'n.id', '=', 'a.descendant_id')
                ->whereColumn('g.tenant_id', 'a.tenant_id')->whereColumn('n.tenant_id', 'a.tenant_id')
                ->whereColumn('n.drive_id', 'a.drive_id')->whereNull('n.trashed_at')
                ->where('a.tenant_id', $scope->scopeId)->where('a.drive_id', $current->id)
                ->where('a.descendant_id', $node ?? $current->root_node_id)->where('a.crosses_boundary', false)
                ->where('g.subject_type', 'org_user')->where('g.subject_id', $scope->actorId)->where('g.scope', 'subtree')
                ->whereIn('g.role_key', $write ? ['writer', 'organizer', 'owner'] : ['reader', 'writer', 'organizer', 'owner'])->lock('for share of g, n nowait')->first();
            if (!$grant || $budget->remainingMs() < 1 || $this->activeGrant !== null) {
                throw new AccessDeniedHttpException();
            }
            $this->activeWrite = $write;
            $this->activeCreatePreview = $canCreatePreview;
            $this->activeGrant = fn (Authorizable $actor, ?AccessScope $access): bool =>
                $actor instanceof Authenticatable && $actor->getAuthIdentifier() === $scope->actorId
                && $this->guard->activeContextOrNull($db)?->matchesTransactionIdentity(OfficeFilesTransactionContext::forCompany($scope))
                && $budget->remainingMs() > 0
                && (!$actor instanceof FilesDrivePrincipal || $actor->can($actor->capability)
                    && ($write ? $actor->capability === FilesDrivePrincipal::WRITE : $actor->capability !== FilesDrivePrincipal::WRITE))
                && ($access === null || ($access->tenantId === $scope->scopeId && $access->driveId === $current->id
                    && $access->profile === $current->profile && $access->driveOwner->type === $current->owner_type
                    && $access->driveOwner->id === $current->owner_id));
            try {
                $result = $publish($db);
                if ($budget->remainingMs() < 1) {
                    throw new AccessDeniedHttpException();
                }

                return $result;
            } finally {
                $this->activeGrant = null;
                $this->activeWrite = false;
                $this->activeCreatePreview = false;
            }
        });
    }

    private function requireDecision(ScopeContext $scope, object $drive, WireDeadlineBudget $budget, bool $write): object
    {
        try {
            $protocol = FilesWireReceiver::protocol($this->app);
            $client = new WireClient($protocol, $this->transport ?? $this->transport(), fn () => $this->database->getConnections());
            $body = [
                'projectId' => $drive->owner_id, 'resourceId' => $drive->id, 'action' => $write ? self::ACTION : 'project.drive.read',
            ];
            // acl_sync_epoch is a lower bound. Before the first fence it is zero, never a Projects epoch.
            $receipt = $client->call(
                new WireOperation('projects.workspace.read_write_scope', 'POST', self::PATH, mutation: false),
                $this->context($scope), UuidV7::generate(), null, json_encode($body, JSON_THROW_ON_ERROR), budget: $budget,
            );
            $decision = $receipt->result->data;
            if ($receipt->result->outcome !== WireOutcome::Applied || $receipt->result->status !== 200 || $receipt->replayed
                || $decision === null || count((array) $decision) !== 3 || ($write ? ($decision->writable ?? null) : ($decision->readable ?? null)) !== true
                || !is_int($decision->aclEpoch ?? null) || $decision->aclEpoch < max(1, $drive->acl_sync_epoch)
                || !is_int($decision->projectVersion ?? null) || $decision->projectVersion < 1 || !$budget->remainingMs()) {
                throw new AccessDeniedHttpException();
            }

            return $decision;
        } catch (Throwable) {
            throw new AccessDeniedHttpException();
        }
    }

    private function context(ScopeContext $scope): WireContext
    {
        $request = $this->app->bound('request') ? $this->app->make('request') : null;
        $versions = [];
        foreach (['role_revision', 'policy_epoch', 'access_epoch', 'org_epoch'] as $name) {
            $key = 'flexcrm.'.$name;
            $value = $scope->extensionGucs[$key] ?? null;
            if ($value === null && $request?->attributes->get(ScopeContext::class) === $scope) {
                $value = $request->attributes->get($key);
            }
            $versions[$name] = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($versions[$name] === false) {
                throw new AccessDeniedHttpException();
            }
        }

        return WireContext::fromClaims($versions + [
            'issuer_cell' => 'files', 'audience_cell' => 'crm', 'account_id' => $scope->accountId,
            'incarnation' => $scope->incarnation, 'company_id' => $scope->scopeId, 'company_mode' => $scope->scopeMode->value,
            'actor_id' => $scope->actorId, 'active_role_id' => $scope->activeRoleId, 'active_role_slug' => $scope->activeRoleSlug,
            'hop_count' => 0, 'nonce' => bin2hex(random_bytes(16)), 'issued_at_unix_ms' => (int) (microtime(true) * 1000),
        ], FilesWireReceiver::protocol($this->app)->headers);
    }

    private function transport(): CurlWireTransport
    {
        $origin = getenv('FLEXCRM_CRM_WIRE_ORIGIN');
        $ca = getenv('FLEXCRM_CRM_WIRE_CA');
        if (!is_string($origin) || !preg_match('#\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z#D', $origin)
            || !is_string($ca) || !str_starts_with($ca, '/') || !is_file($ca)) {
            throw new AccessDeniedHttpException();
        }

        return new CurlWireTransport(['crm' => $origin], static function (string $url) use ($ca): CurlHandle {
            $handle = curl_init($url);
            if (!$handle || !curl_setopt_array($handle, [CURLOPT_CAINFO => $ca, CURLOPT_MAXFILESIZE => 8192])) {
                throw new AccessDeniedHttpException();
            }

            return $handle;
        });
    }
}
