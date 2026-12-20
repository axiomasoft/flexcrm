<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\Json\StrictJsonLexicalGuard;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\DocumentVaultPayloadOutput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ReadDrivePageInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadDrivePageRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadNodeInspectorRepository;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Vaulter\Documents\DocumentsManager;

#[Operation(id: 'files.nodes.resolve_pointer', transactional: false, summary: 'Resolve a readable, published Vaulter revision.')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/nodes/{node}/resolve-pointer')]
#[RequiresPermission('files.objects.read')]
#[RequiresEntitlement(featureKey: 'files.vault.enabled')]
final readonly class SelectRevisionAction
{
    public const string INPUT = SelectRevisionInput::class;

    /** @param list<string> $protectedProfiles Profiles with both host retention and purge guards qualified. */
    public function __construct(
        private ReadDrivePageRepository $pages,
        private ReadNodeInspectorRepository $inspector,
        private Request $request,
        private DocumentsManager $documents,
        private array $protectedProfiles = [],
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] SelectRevisionInput $input, OperationContext $context): DocumentVaultPayloadOutput
    {
        [$scope, $actor] = RequireFilesScope::resolve($this->request);
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || $context->channel !== 'rest'
            || $context->accountId->value !== $scope->accountId || $context->activeCompanyId?->value !== $scope->scopeId
            || $context->actorUserId->value !== $scope->actorId || $context->activeRoleId?->value !== $scope->activeRoleId) {
            throw new AccessDeniedHttpException();
        }
        $input->validateRequest($this->request);

        return new DocumentVaultPayloadOutput(['mode' => $input->mode] + $this->resolve($actor, $input));
    }

    /**
     * A pointer identifies a selection only. An open requires a fresh Files decision.
     *
     * @return array{pointerRef: string, scan: 'clean', revisionKind: string, revisionId: string, expiresAt: string}
     */
    public function resolve(FilesDrivePrincipal $actor, SelectRevisionInput $input): array
    {
        if (!$actor->can(FilesDrivePrincipal::READ) || $actor->scope->scopeMode !== ScopeMode::Scoped
            || $actor->scope->visibleScopeIds !== [$actor->scope->scopeId]) {
            throw new AccessDeniedHttpException();
        }
        $drive = $this->pages->driveOf($actor, $input->node);

        return $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $input): array {
            $revision = $this->inspect($db, $actor, $drive, $input);

            return [
                'pointerRef' => UuidV7::generate(),
                'scan' => 'clean',
                'revisionKind' => $revision['kind'],
                'revisionId' => $revision['id'],
                'expiresAt' => gmdate(DATE_ATOM, time() + 30),
            ];
        });
    }

    /**
     * Called inside the current drive's read or write decision, including on command replay.
     *
     * @return array{kind: string, id: string, retained: bool}
     */
    public function inspect(Connection $db, FilesDrivePrincipal $actor, string $drive, SelectRevisionInput $input, bool $retain = false): array
    {
        $actor->assertCurrent($db);
        if (!$actor->can($retain ? FilesDrivePrincipal::WRITE : FilesDrivePrincipal::READ)
            || ($retain && $input->mode !== 'pin')) {
            throw new AccessDeniedHttpException();
        }
        [$visible] = $this->inspector->visible($db, $actor, $drive, [$input->node], $this->request);
        $company = $actor->scope->scopeId ?? throw new AccessDeniedHttpException();
        $lock = $retain ? 'for update nowait' : 'for share nowait';
        $node = $db->table('files.v_nodes')->where('tenant_id', $company)->where('id', $input->node)
            ->where('drive_id', $drive)->whereNull('trashed_at')->lock($lock)->first(['profile', 'kind'])
            ?? throw new NotFoundHttpException();
        if (($visible['abilities']['view'] ?? false) !== true || $visible['kind'] !== $node->kind) {
            throw new NotFoundHttpException();
        }
        $file = $node->kind === 'file';
        if (!$file && $node->kind !== 'document') {
            throw new UnprocessableEntityHttpException();
        }
        if (($file && ($visible['abilities']['download'] ?? false) !== true)
            || ($retain && ($visible['abilities']['edit'] ?? false) !== true)) {
            throw new AccessDeniedHttpException();
        }
        if ($input->mode === 'pin' && !in_array($node->profile, $this->protectedProfiles, true)) {
            throw new HttpException(423, 'Revision protection is unavailable for this profile.');
        }

        $owner = $db->table($file ? 'files.v_files' : 'files.v_documents')
            ->where('tenant_id', $company)->where('node_id', $input->node)->lock($lock)
            ->first($file ? ['id', 'current_revision_id'] : ['id', 'type', 'current_revision_id'])
            ?? throw new NotFoundHttpException();
        $id = $input->select($owner->current_revision_id);
        $revision = $db->table($file ? 'files.v_file_revisions' : 'files.v_document_revisions')
            ->where('tenant_id', $company)->where($file ? 'file_id' : 'document_id', $owner->id)
            ->where('id', $id)->lock($lock)->first($file
                ? ['status', 'scan_status', 'quarantined_at', 'blob_id', 'manifest_blob_id', 'keep_forever']
                : ['status', 'type', 'keep_forever']) ?? throw new NotFoundHttpException();

        if ($file) {
            $this->requireCleanFile($db, $company, $id, $revision);
        } else {
            // Native Vaulter checkpoints have a structured payload, no binary scan column.
            $payload = $db->table('files.v_document_revision_payloads')->where('tenant_id', $company)
                ->where('revision_id', $id)->whereNotNull('content')->lock('for share nowait')->value('content_hash');
            if ($revision->status !== 'committed' || $revision->type !== $owner->type
                || $this->documents->types()->find($owner->type) === null
                || !is_string($payload) || !preg_match('/\A[0-9a-f]{64}\z/', $payload)) {
                throw new UnprocessableEntityHttpException();
            }
        }

        // An inherited grant may expire or be revoked while the revision is checked.
        [$current] = $this->inspector->visible($db, $actor, $drive, [$input->node], $this->request);
        if ($current['abilities'] !== $visible['abilities']) {
            throw new AccessDeniedHttpException();
        }

        return ['kind' => $node->kind, 'id' => $id, 'retained' => $revision->keep_forever];
    }

    private function requireCleanFile(Connection $db, string $company, string $id, \stdClass $revision): void
    {
        if (!in_array($revision->status, ['committed', 'superseded'], true) || $revision->scan_status !== 'clean'
            || $revision->quarantined_at !== null || ($revision->blob_id === null && $revision->manifest_blob_id === null)) {
            throw new UnprocessableEntityHttpException();
        }
        $required = $db->table('files.v_file_revision_blobs')->where('tenant_id', $company)
            ->where('file_revision_id', $id)->select('blob_id');
        foreach (array_filter([$revision->blob_id, $revision->manifest_blob_id]) as $blob) {
            $required->union($db->query()->selectRaw('CAST(? AS uuid) AS blob_id', [$blob]));
        }
        $intact = $db->table('files.v_blobs')->where('tenant_id', $company)->whereIn('id', $required)
            ->where('status', 'committed')->whereNull('integrity_failed_at')->whereNull('quarantined_at')
            ->select('id')->lock('for share nowait');
        if ($db->query()->fromSub($intact, 'intact')->count() !== $db->query()->fromSub($required, 'required')->count()) {
            throw new UnprocessableEntityHttpException();
        }
    }
}

final readonly class SelectRevisionInput
{
    public function __construct(
        #[FromRoute] public string $node,
        public string $mode,
        public string $purpose,
        public ?string $revisionId = null,
    ) {
        if (!ReadDrivePageInput::uuid($node) || !in_array($mode, ['live', 'pin'], true)
            || !in_array($purpose, ['message_attachment', 'task_result'], true)
            || ($purpose === 'task_result' && $mode !== 'pin') || ($mode === 'pin' && $revisionId === null)
            || ($revisionId !== null && !ReadDrivePageInput::uuid($revisionId))) {
            throw new UnprocessableEntityHttpException();
        }
    }

    public function validateRequest(Request $request): void
    {
        $body = (new StrictJsonLexicalGuard())->decodeStrict($request->getContent());
        $expected = ['mode' => $this->mode, 'purpose' => $this->purpose];
        if ($this->revisionId !== null) {
            $expected['revisionId'] = $this->revisionId;
        }
        if ($request->route('node') !== $this->node || $request->query() !== [] || count($body) !== count($expected)
            || !array_all($expected, static fn ($value, $key) => ($body[$key] ?? null) === $value)) {
            throw new UnprocessableEntityHttpException();
        }
    }

    public function select(?string $head): string
    {
        if ($this->mode === 'live' && $this->revisionId !== null && $head !== $this->revisionId) {
            throw new ConflictHttpException('The selected revision is no longer current.');
        }

        return ($this->mode === 'pin' ? $this->revisionId : $head) ?? throw new UnprocessableEntityHttpException();
    }
}
