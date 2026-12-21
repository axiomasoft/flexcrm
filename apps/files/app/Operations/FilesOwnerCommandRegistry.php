<?php

declare(strict_types=1);

namespace FlexCrm\Files\Operations;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Server\WireKernel;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Files\FilesHttpTenantResolver;
use FlexCrm\Modules\DocumentTemplates\Presentation\Wire\ReadSigningEvidenceWireHandler;
use FlexCrm\Modules\DocumentTemplates\Presentation\Wire\RecordSigningEvidenceWireHandler;
use FlexCrm\Modules\DocumentVault\Application\Actions\EnsureEntityDriveAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\EnsureEntityDriveInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgSubjectDirectory;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesWireReceiver;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\ProjectDriveProfile;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Routes\FilesApiServiceProvider;
use FlexCrm\Modules\DocumentVault\Presentation\Wire\ApplyProjectFenceHandler;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuid;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use JsonException;
use PDOException;
use RuntimeException;

final readonly class FilesOwnerCommandRegistry implements AuthorizerInterface, EpochFenceReaderInterface
{
    public const string ENSURE = '/internal/v1/files/drives/ensure-entity-drive';
    public const string FENCE = '/internal/v1/files/projects/fence';
    public const string SIGNING_EVIDENCE_RECORD = RecordSigningEvidenceWireHandler::PATH;
    public const string SIGNING_EVIDENCE_STATUS = ReadSigningEvidenceWireHandler::PATH;
    public const array ROUTES = [
        self::ENSURE => 'files.drives.ensure_entity_drive',
        self::FENCE => 'files.projects.fence',
        self::SIGNING_EVIDENCE_RECORD => RecordSigningEvidenceWireHandler::OPERATION,
        self::SIGNING_EVIDENCE_STATUS => ReadSigningEvidenceWireHandler::OPERATION,
    ];
    public const array WORKER_ROUTES = [
        self::FENCE => true,
        self::SIGNING_EVIDENCE_RECORD => true,
    ];
    private const array SERVICE_GRANTS = [
        'files.drives.ensure_entity_drive' => [
            'files.drive.ensure' => ['central', 'crm', 'messenger', 'feed', 'files', 'ai'],
        ],
    ];

    public function __construct(private Application $app) {}

    public static function operation(string $path): WireOperation
    {
        $name = self::ROUTES[$path] ?? throw self::denied();

        return new WireOperation($name, 'POST', $path, mutation: $path !== self::SIGNING_EVIDENCE_STATUS);
    }

    /** Issuer, company and purpose are established before entering a Selection, also on replay. */
    public static function validate(WireCall $call): void
    {
        $identity = $call->context;
        $input = $call->payload();
        if ((self::ROUTES[$call->operation->path] ?? null) !== $call->operation->name
            || $identity->scopeMode !== ScopeMode::Scoped || $identity->audienceCell !== 'files'
            || $identity->scopeId === null || $identity->activeRoleId === null || $identity->activeRoleSlug === null
            || min($identity->roleRevision, $identity->accessEpoch, $identity->orgEpoch, $identity->policyEpoch) < 1
            || ($call->operation->path === self::FENCE && $identity->issuerCell !== 'crm')) {
            throw self::denied();
        }
        if ($call->operation->path === self::FENCE) {
            ApplyProjectFenceHandler::validate($call);

            return;
        }
        if ($call->operation->path === self::SIGNING_EVIDENCE_RECORD) {
            RecordSigningEvidenceWireHandler::validate($call);

            return;
        }
        if ($call->operation->path === self::SIGNING_EVIDENCE_STATUS) {
            ReadSigningEvidenceWireHandler::validate($call);

            return;
        }
        $issuers = self::SERVICE_GRANTS[$call->operation->name]['files.drive.ensure'] ?? [];
        if (!in_array($identity->issuerCell, $issuers, true)
            || (($input->entity_type ?? null) === ProjectDriveProfile::OWNER
                && ($identity->issuerCell !== 'crm' || ($input->profile ?? null) !== 'crm_entity'))) {
            throw self::denied();
        }
        if (array_diff(array_keys((array) $input), ['entity_type', 'entity_id', 'profile', 'seed_folders'])
            || !is_string($input->entity_type ?? null) || !is_string($input->entity_id ?? null) || !Str::isUuid($input->entity_id)
            || !in_array($input->profile ?? null, ['crm_entity', 'entity_drive', 'company_drive', 'personal_drive', 'vertical_object'], true)
            || (property_exists($input, 'seed_folders') && (!is_array($input->seed_folders) || count($input->seed_folders) > 100))) {
            throw new WireError('invalid_drive_request', 422, 'Invalid entity drive request.');
        }
        $names = [];
        foreach ($input->seed_folders ?? [] as $name) {
            if (!is_string($name) || trim($name) === '' || in_array($name, ['.', '..'], true) || mb_strlen($name) > 255
                || preg_match('~[\x00-\x1f/\\\\]~u', $name) || isset($names[mb_strtolower($name)])) {
                throw new WireError('invalid_drive_folder', 422, 'Invalid seed folder.');
            }
            $names[mb_strtolower($name)] = true;
        }
    }

    public static function scope(Application $app, WireCall $call): ScopeContext
    {
        self::validate($call);
        $tenant = FilesHttpTenantResolver::deployedBinding($app);
        $identity = $call->context;
        if ($tenant === null || $tenant->accountId !== $identity->accountId || $tenant->incarnation !== $identity->incarnation
            || $tenant->resourceRef !== 'account:'.$tenant->accountId) {
            throw self::denied();
        }

        return OfficeFilesTransactionContext::forCompany(new ScopeContext(
            'flexcrm', $tenant->accountId, $tenant->incarnation, $identity->scopeId, ScopeMode::Scoped,
            [$identity->scopeId], $identity->actorId, $identity->activeRoleId, SchemaSearchPath::from(['files', 'ext']),
            activeRoleSlug: $identity->activeRoleSlug, scopeGucNoun: 'company',
            binding: new TenantBindingExpectation($tenant->resourceRef, $tenant->incarnation, $tenant->recoveryGeneration),
            statementTimeoutMs: $call->deadline->statementTimeoutMs(),
        ));
    }

    public function authorize(WireCall $call, ScopeContext $scope): AuthzSnapshot
    {
        $identity = $call->context;

        return new AuthzSnapshot($identity->policyEpoch, $identity->roleRevision, $identity->accessEpoch, $identity->orgEpoch);
    }

    public function assertCurrent(ConnectionInterface $transaction, WireCall $call, AuthzSnapshot $snapshot): void
    {
        $transaction->statement("SET LOCAL lock_timeout = '1ms'");
        $this->app->make(PgSubjectDirectory::class)->requireActiveRole($transaction, self::scope($this->app, $call));
    }

    public function execute(WireRequest $request, int $expiresMs): WireResponse
    {
        $operation = self::operation($request->path);
        $db = $this->app->make('db')->connection('pgsql');
        $worker = isset(self::WORKER_ROUTES[$operation->path]);
        $login = $worker ? 'office_files_worker' : 'office_files_runtime';
        PostgresIdentity::verify($db->getPdo(), $db->getDatabaseName(), $login, restricted: true);
        $store = new WireCommandStore('files', 'files_wire_commands', false);
        $protocol = FilesWireReceiver::protocol($this->app);
        $preVerification = null;
        $kernel = new WireKernel($protocol, $db, $store, $this, $this,
            function (WireCall $call) use ($db, $expiresMs, $store, &$preVerification): ScopeContext {
                $scope = self::scope($this->app, $call);
                $this->checkDeadline($call, $expiresMs);
                if ($call->operation->path === self::SIGNING_EVIDENCE_RECORD) {
                    $preVerification = $this->app->make(RecordSigningEvidenceWireHandler::class)
                        ->verifyOutsideTransaction($db, $call);
                    $this->checkDeadline($call, $expiresMs);
                }
                if ($call->operation->path === self::ENSURE) {
                    $this->requireDriveEntitlement($scope, $call->context->policyEpoch);
                    $this->checkDeadline($call, $expiresMs);
                }
                // WireKernel observes a receipt before authorize(). Enforce current access first.
                $this->app->make(OfficeFilesTransactionContext::class)->run($db, $scope,
                    function (Connection $db) use ($call, $scope, $store): void {
                        $this->assertCurrent($db, $call, $this->authorize($call, $scope));
                        $receipt = $store->observeReplay($db, $call);
                        if ($receipt && $call->operation->path === self::ENSURE) {
                            $drive = $receipt->data;
                            $root = $db->table('files.v_drives as d')->join('files.v_nodes as n', 'n.id', '=', 'd.root_node_id')
                                ->whereColumn('n.drive_id', 'd.id')->whereColumn('n.tenant_id', 'd.tenant_id')
                                ->where('d.tenant_id', $scope->scopeId)->where('d.id', $drive->drive_id)
                                ->where('d.owner_id', $call->payload()->entity_id)->where('d.status', 'active')
                                ->where('n.id', $drive->root_node_id)->whereNull('n.parent_id')->whereNull('n.trashed_at')
                                ->where('n.kind', 'folder')->whereColumn('n.profile', 'd.profile');
                            if ($call->payload()->entity_type === ProjectDriveProfile::OWNER) {
                                $root->where('d.owner_type', ProjectDriveProfile::OWNER)->where('d.profile', ProjectDriveProfile::PROFILE);
                            }
                            if (!$root->exists() || !$db->table('files.v_node_grants')
                                ->where('tenant_id', $scope->scopeId)->where('node_id', $drive->root_node_id)
                                ->where('subject_type', 'org_user')->where('subject_id', $scope->actorId)
                                ->where('scope', 'subtree')->whereIn('role_key', ['writer', 'organizer', 'owner'])->exists()) {
                                throw self::denied();
                            }
                        }
                    });

                return $scope;
            },
        );

        return $kernel->handle($request, $operation, function (WireCall $call, Connection $db) use ($worker, $expiresMs, &$preVerification): WireResult {
            $scope = self::scope($this->app, $call);
            $result = $this->app->make(TenantSqlGuard::class)->within($db, $scope, function () use ($call, $scope, $worker, $db, $preVerification): WireResult {
                try {
                    if ($call->operation->path === self::SIGNING_EVIDENCE_RECORD) {
                        return $this->app->make(RecordSigningEvidenceWireHandler::class)
                            ->execute($call, $db, $scope, $preVerification ?? ['ok' => false, 'reasonCode' => 'artifact_unavailable']);
                    }
                    if ($call->operation->path === self::SIGNING_EVIDENCE_STATUS) {
                        return $this->app->make(ReadSigningEvidenceWireHandler::class)->execute($call, $db, $scope);
                    }

                    return $worker
                        ? $this->app->make(ApplyProjectFenceHandler::class)->execute($call, $db, $scope)
                        : $this->ensure($call, $scope);
                } catch (DomainProblem $problem) {
                    throw new WireError('drive_refused', $problem->httpStatus(), 'Drive provisioning was refused.');
                } catch (PDOException $error) {
                    if (in_array($error->errorInfo[0] ?? null, ['55P03', '23505'], true)) {
                        throw new WireError('project_drive_conflict', 409, 'Project drive is busy or conflicting.', true);
                    }
                    throw $error;
                }
            });
            $this->checkDeadline($call, $expiresMs);

            return $result;
        });
    }

    private function requireDriveEntitlement(ScopeContext $scope, int $policyEpoch): void
    {
        try {
            $grant = FilesApiServiceProvider::ownerTariff($this->app)->requireFeature(
                $scope->accountId, FilesApiServiceProvider::DRIVE_FEATURE, true, $policyEpoch,
            );
        } catch (RuntimeException | JsonException) {
            throw new WireError('files.entitlement_unavailable', 503, 'Files entitlement unavailable.', true);
        }
        if (!$grant->allowed || $grant->stale || $grant->policyEpoch !== $policyEpoch) {
            throw new WireError('files.entitlement_denied', 403, 'Current Files entitlement required.');
        }
    }

    private function checkDeadline(WireCall $call, int $expiresMs): void
    {
        if ($expiresMs <= microtime(true) * 1000 || $call->deadline->remainingMs() <= 0) {
            throw new WireError('owner_deadline_expired', 503, 'Owner command expired.', true, 1);
        }
    }

    private function ensure(WireCall $call, ScopeContext $scope): WireResult
    {
        $input = $call->payload();
        $context = new OperationContext(
            SdkUuid::fromString($scope->accountId), SdkUuid::fromString($scope->scopeId), $scope->scopeMode->value,
            $scope->visibleScopeIds, SdkUuid::fromString($scope->actorId), SdkUuid::fromString($scope->activeRoleId),
            null, [], $call->context->policyEpoch, SdkUuid::fromString($call->operationId), $call->idempotencyKey,
            $call->traceparent, hrtime(true) + $call->deadline->remainingMs() * 1_000_000, 'wire', $call->context->issuerCell,
        );
        $action = $this->app->make(EnsureEntityDriveAction::class);
        $receipt = $action->execute(new EnsureEntityDriveInput(
            $input->profile, $input->entity_type, $input->entity_id, $input->seed_folders ?? [],
        ), $context);

        return WireResult::applied((object) ['drive_id' => $receipt->driveId, 'root_node_id' => $receipt->rootNodeId]);
    }

    private static function denied(): WireError
    {
        return new WireError('forbidden_issuer', 403, 'The signed command has no authority over this resource.');
    }
}
