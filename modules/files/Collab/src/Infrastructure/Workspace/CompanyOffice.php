<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Workspace;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\DocumentVault\Infrastructure\Workspace\DriveOffice;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Vaulter\Collaboration\HocuspocusCollaborationDriver;
use Vaulter\Collaboration\Http\Controllers\Collaboration as Hub;
use Vaulter\Documents\Access\CollaborationAccessPolicy;
use Vaulter\Documents\Actions\Comments\AddCommentAction;
use Vaulter\Documents\Actions\Comments\ResolveCommentAction;
use Vaulter\Documents\Actions\Documents\ChangeDocumentWriteModeAction;
use Vaulter\Documents\Actions\Documents\CreateDocumentAction;
use Vaulter\Documents\Data\Comments\AddCommentInput;
use Vaulter\Documents\Data\Comments\ResolveCommentInput;
use Vaulter\Documents\Data\Documents\CreateDocumentInput;
use Vaulter\Documents\Models\Comments\NodeComment;
use Vaulter\Documents\Repositories\Comments\NodeCommentReadRepository;
use Vaulter\Documents\Types\RichTextDocumentType;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Actions\Nodes\CreateFolderAction;
use Vaulter\Drive\Actions\Nodes\RenameNodeAction;
use Vaulter\Drive\Data\Nodes\CreateFolderInput;
use Vaulter\Drive\Data\Nodes\RenameNodeInput;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\OnNameConflict;
use Vaulter\Drive\Exceptions\Nodes\NodeNameConflictException;
use Vaulter\Drive\Exceptions\Nodes\StaleNodeException;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Operations\NodeLocator;
use Vaulter\Drive\Profiles\ProfilePolicy;
use Vaulter\Drive\Repositories\NodeReadRepository;
use Vaulter\Drive\Support\NodeName;
use Vaulter\Exceptions\Concurrency\StaleWriteException;
use Vaulter\ValueObjects\Access\Actor;

final readonly class CompanyOffice implements DriveOffice
{
    private DriveContext $context;

    public function __construct(Drive $drive, string $user, bool $write)
    {
        $access = new OfficeAccess($drive->tenant_id, $user, $drive->id, $write);
        app()->instance(OfficeAccess::class, $access);
        $this->context = DriveContext::for($drive, Actor::user($access->user), (string) Str::uuid());
    }

    public function create(string $kind, string $parent, ?string $name): string
    {
        try {
            $folder = app(NodeLocator::class)->find($this->context, $parent);
            app(OperationGuard::class)->authorizeCreate($this->context, $folder);
            $drive = $this->context->drive;
            if ($kind === 'folder') {
                abort_if($name === null, 422);

                return app(CreateFolderAction::class)->execute($this->context, new CreateFolderInput($drive, $name, $folder))->id;
            }
            $type = app(RichTextDocumentType::class);
            app(ProfilePolicy::class)->assertDocumentType($drive, $type->key());
            $create = fn (string $title, OnNameConflict $conflict) => app(CreateDocumentAction::class)->execute(
                $this->context,
                new CreateDocumentInput($drive, $title, $type->defaultContent(), $folder, $type->key(), $type->schemaVersion(), $conflict),
            );
            try {
                $created = $name === null
                    ? $create('Новый документ', OnNameConflict::Rename)
                    : $create($name, OnNameConflict::Fail);
            } catch (NodeNameConflictException $e) {
                if ($name !== null) {
                    throw $e;
                }
                // Continue the numbering once Vaulter has exhausted its bounded list of candidates.
                $stem = NodeName::key('Новый документ');
                $used = app(NodeReadRepository::class)->children($drive, $folder)->reorder()
                    ->where('name_key', 'like', $stem.' (%)')->pluck('name_key')->flip();
                $number = 2;
                while ($used->has($stem.' ('.$number.')')) {
                    $number++;
                }
                $created = $create('Новый документ ('.$number.')', OnNameConflict::Rename);
            }
            // Commit the journal generation before any browser (including a reader) joins.
            [, $node, $document] = app(CollaborationAccessPolicy::class)->evaluateForSession($this->context, $created->id, 1);
            app(StateMachineSqlGuard::class)->runGuarded('vaulter.document.journal', ['v_collaboration_commands'],
                fn () => app(ChangeDocumentWriteModeAction::class)->execute($this->context, $node, $document->collab_epoch, $document->state_version, 1),
                $node->getConnection());

            return $created->id;
        } catch (NodeNameConflictException) {
            abort(409);
        }
    }

    public function rename(string $id, string $name, int $sequence): void
    {
        $node = app(NodeLocator::class)->find($this->context, $id);
        app(OperationGuard::class)->authorize($this->context, Ability::Edit, $node);
        try {
            app(RenameNodeAction::class)->execute($this->context, new RenameNodeInput($node, $name, $sequence));
        } catch (NodeNameConflictException) {
            abort(409);
        } catch (StaleNodeException) {
            abort(412);
        }
    }

    public function comments(string $node, string $action, array $input): array
    {
        $target = app(NodeLocator::class)->find($this->context, $node);
        $ability = $action === 'document-comments' ? Ability::View : Ability::Edit;
        app(OperationGuard::class)->authorize($this->context, $ability, $target);
        $comments = app(NodeCommentReadRepository::class)->forNode($target);
        if ($action === 'document-comments') {
            return ['items' => $comments->orderBy('id')->get()->map(static fn (NodeComment $comment) => [
                'id' => $comment->id, 'parent' => $comment->parent_id, 'author' => $comment->author_id,
                'body' => $comment->body, 'at' => $comment->created_at, 'resolved' => $comment->isResolved(),
                'version' => $comment->version, 'quote' => $comment->anchor['quote'] ?? null,
                'start' => $comment->anchor['start']['rel'] ?? null, 'end' => $comment->anchor['end']['rel'] ?? null,
            ])];
        }
        $thread = null;
        if ($action !== 'document-comment') {
            $thread = $comments->whereNull('parent_id')->whereKey($input['thread'])->first() ?? abort(404);
        }
        if ($action === 'document-resolve') {
            try {
                $comment = app(ResolveCommentAction::class)->execute($this->context,
                    new ResolveCommentInput($thread, (int) $input['version']), reopen: ! $input['resolved']);
            } catch (StaleWriteException) {
                abort(409);
            }
        } else {
            abort_if($thread?->isResolved(), 409);
            $anchor = $thread ? null : [
                'schema' => 1, 'block_id' => 'default', 'quote' => $input['quote'],
                'start' => ['rel' => $input['start'], 'assoc' => 0],
                'end' => ['rel' => $input['end'], 'assoc' => -1],
            ];
            $comment = app(AddCommentAction::class)->execute($this->context, $target,
                new AddCommentInput($input['body'], $thread?->id, $anchor));
        }

        return ['id' => $comment->id];
    }

    public function hub(string $operation): JsonResponse
    {
        $controller = match ($operation) {
            'ownership/acquire', 'ownership/renew', 'commands/next', 'commands/settle' => Hub\HubCommandController::class,
            'authenticate' => Hub\HubAuthenticateController::class,
            'load' => Hub\HubLoadController::class,
            'append' => Hub\HubAppendController::class,
            'renew' => Hub\HubRenewController::class,
            'recheck' => Hub\HubRecheckController::class,
            'compaction/lease' => Hub\HubCompactionLeaseController::class,
            'checkpoint' => Hub\HubCheckpointController::class,
            default => abort(404),
        };

        // GenerationCloser rejects obsolete running commands on document updates.
        if ($operation === 'checkpoint' || $operation === 'commands/settle') {
            return app(StateMachineSqlGuard::class)->runGuarded('vaulter.document.'.$operation,
                ['v_collaboration_commands'], fn () => app($controller)(request()), $this->context->drive->getConnection());
        }

        return app($controller)(request());
    }

    public function session(string $node): array
    {
        $decision = app(CollaborationAccessPolicy::class)->evaluate($this->context, $node, clientSchemaVersion: 1);

        return app(HocuspocusCollaborationDriver::class)->issueSession($decision->grant)->toArray();
    }
}
