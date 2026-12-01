<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\OfficeCollab\Application\Bridge\Services\PublishReviewBridge;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewSuggestions;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Outbox\SuggestionDecisionBridge;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Vaulter\Collaboration\Persistence\UpdateLog;
use Vaulter\Data\Page;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\DriveHandle;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Operations\OperationKind;
use Vaulter\Drive\Exceptions\Nodes\InvalidCursorException;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Contracts\ContentProtectionPolicy;
use Vaulter\EditorPro\Review\Contracts\ProposalVisibilityPolicy;
use Vaulter\EditorPro\Review\Data\StructuralSuggestionInput;
use Vaulter\EditorPro\Review\Data\TextSuggestion;
use Vaulter\EditorPro\Review\Data\TextSuggestionInput;
use Vaulter\EditorPro\Review\Repositories\SuggestionRepository;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\EditorPro\Review\Suggestions\ReviewCapabilities;
use Vaulter\EditorPro\Review\Suggestions\SnapshotStructuralEdit;
use Vaulter\EditorPro\Review\Suggestions\SuggestionOverlapDetector;
use Vaulter\EditorPro\Review\Support\OfficeSuggestionVisibility;

final readonly class VaulterReviewSuggestions implements ReviewSuggestions
{
    private const string TABLE = 'files.v_document_suggestions';

    public function __construct(
        private EditorDocumentSession $session,
        private DocumentsManager $documents,
        private ReviewManager $review,
        private SuggestionRepository $suggestions,
        private PublishReviewBridge $bridge,
        private SuggestionDecisionBridge $decisions,
        private OfficeSuggestionVisibility $visibility,
        private Container $container,
        private ReviewCapabilities $capabilities,
        private SnapshotStructuralEdit $editor,
        private SuggestionOverlapDetector $overlap,
        private OperationGuard $access,
        private UpdateLog $updates,
        private ?ContentProtectionPolicy $protection = null,
    ) {}

    public function page(ScopeContext $scope, Authorizable $actor, string $node, ListOptions $options): Page
    {
        return $this->session->run($scope, $actor, $node, Ability::View, OperationKind::Metadata, function (
            Connection $db, DriveHandle $drive, Node $row, DriveContext $context
        ) use ($scope, $node, $options): Page {
            $metadata = $this->documents->in($drive)->metadata($node);
            // Vaulter's operations pagination also settles pending journal writes.
            $query = $this->suggestions->forDocument($db, $metadata->documentId, $metadata->generation)
                ->where('tenant_id', $scope->scopeId);
            if ($options->cursor !== null) {
                if (!Str::isUuid($options->cursor)) {
                    throw InvalidCursorException::invalid();
                }
                $query->where('id', '>', strtolower($options->cursor));
            }
            $query = $this->visibility->apply($query, $context);
            if ($this->container->bound(ProposalVisibilityPolicy::class)) {
                $query = $this->visibility->withPhase($query);
            }
            $items = $this->suggestions->read($query->limit($options->perPage + 1));
            if (count($items) > $options->perPage) {
                array_pop($items);

                return new Page($items, $items[array_key_last($items)]->id);
            }

            return new Page($items, null);
        });
    }

    public function propose(ScopeContext $scope, Authorizable $actor, string $node, TextSuggestionInput|StructuralSuggestionInput $input): TextSuggestion
    {
        return $this->session->run($scope, $actor, $node, Ability::Comment, OperationKind::Mutation, function (
            Connection $db, DriveHandle $drive, Node $row, DriveContext $context
        ) use ($scope, $node, $input): TextSuggestion {
            if ($this->protection?->allowsWrite($context, $node, 'review.suggestions.save') === false) {
                throw new AccessDeniedHttpException();
            }
            $documents = $this->documents->in($drive);
            $documents->lockForRelatedWrite($node);
            $this->access->authorize($context, Ability::Comment, $row, OperationKind::Mutation);
            $meta = $documents->metadata($node);
            $this->capabilities->assertDocumentSupported($meta->type, $meta->schemaVersion);
            $this->capabilities->assertInputSupported($input);
            $log = $meta->writeMode === 'journal' ? $this->updates->snapshot($node, $meta->generation) : null;
            $position = ($log?->headSeq ?? 0) > 0 ? $log->headSeq : $meta->stateVersion;
            if ($input->generation !== $meta->generation || $input->basePosition !== $position || $input->schemaVersion !== $meta->schemaVersion) {
                throw new ConflictHttpException('The suggestion base is stale.');
            }
            if ($log !== null && $log->tail !== []) {
                throw new ConflictHttpException('The collaboration snapshot is awaiting projection.');
            }

            $doc = $log?->content ?? $documents->content($node)->content->toArray();
            $this->editor->apply($doc, $input);
            $subject = $context->actor->ref();
            $author = str_replace(['%', ':'], ['%25', '%3A'], (string) $subject->type).':'
                .str_replace(['%', ':'], ['%25', '%3A'], (string) $subject->id);
            $selector = $input instanceof StructuralSuggestionInput ? $input->selector : [];
            unset($selector['container_anchor']);
            $container = $this->overlap->container($input, $doc);
            if ($container !== null) {
                $selector['container_anchor'] = $container;
            }
            $payload = $input instanceof StructuralSuggestionInput ? $input->payload : ['before' => $input->before, 'after' => $input->after];
            $values = [
                'tenant_id' => $scope->scopeId,
                'document_id' => $meta->documentId,
                'group_id' => $input->groupId,
                'generation' => $input->generation,
                'base_position' => $input->basePosition,
                'schema_version' => $input->schemaVersion,
                'author_subject' => $author,
                'kind' => $input->kind,
                'target_block_id' => $input->targetBlockId,
                'target_selector' => SuggestionRepository::selector($input->from, $input->to, null, extra: $selector),
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ];
            $query = $this->rows($db, $scope, $meta->documentId)->where('id', $input->id);
            if ($query->exists()) {
                return $this->assertReplay($query, $values);
            }

            $this->suggestions->assertOpenCapacity($db, $meta->documentId, $input->generation, null);
            if ($this->rows($db, $scope, $meta->documentId)->where('group_id', $input->groupId)
                ->where(static fn (Builder $rows) => $rows->where('author_subject', '<>', $author)->orWhere('state', '<>', 'open')
                    ->orWhereNotNull('proposal_id')->orWhereRaw("pg_catalog.jsonb_exists(provenance_json, 'pending_journal')"))->exists()) {
                throw new ConflictHttpException('The suggestion group cannot be extended.');
            }
            if ($db->table(self::TABLE)->insertOrIgnore(['id' => $input->id, ...$values]) !== 1) {
                throw new ConflictHttpException('The suggestion identifier is already in use.');
            }

            return $this->suggestions->read($query)[0];
        });
    }

    public function decide(
        ScopeContext $scope, Authorizable $actor, string $node, string $id, int $generation, int $version, string $command, bool $accept,
    ): TextSuggestion {
        return $this->session->run($scope, $actor, $node, Ability::Edit, OperationKind::Mutation, function (
            Connection $db, DriveHandle $drive
        ) use ($scope, $node, $id, $generation, $version, $command, $accept): TextSuggestion {
            $documents = $this->documents->in($drive);
            $documents->lockForRelatedWrite($node);
            $document = $documents->metadata($node)->documentId;
            $operations = $this->review->suggestions($drive);
            $previous = $this->suggestions->read($this->rows($db, $scope, $document)->where('id', $id))[0] ?? null;
            if ($previous === null) {
                throw new ConflictHttpException('The suggestion is unavailable.');
            }

            $decision = $accept
                ? $operations->accept($node, $id, $generation, $version, $command)
                : $operations->reject($node, $id, $generation, $version, $command);
            if ($previous->state === 'open' && !$previous->isPendingJournal()) {
                $this->rows($db, $scope, $document)->where('id', $id)->update([
                    'bridge_context' => json_encode($this->bridge->origin($scope), JSON_THROW_ON_ERROR),
                ]);
            }
            $this->decisions->publish($db, $scope, $node, $document, $id);

            return $decision;
        });
    }

    /** @param array<string, int|string|null> $values */
    private function assertReplay(Builder $query, array $values): TextSuggestion
    {
        $matches = (clone $query)->where('state', 'open')->where('version', 1)->whereNull('proposal_id');
        foreach (['payload', 'target_selector'] as $json) {
            $matches->whereRaw($json.' = CAST(? AS jsonb)', [$values[$json]]);
            unset($values[$json]);
        }
        if (!$matches->where($values)->exists()) {
            throw new ConflictHttpException('The suggestion identifier is already in use.');
        }

        return $this->suggestions->read($query)[0];
    }

    private function rows(Connection $db, ScopeContext $scope, string $document): Builder
    {
        return $db->table(self::TABLE)->where('tenant_id', $scope->scopeId)->where('document_id', $document);
    }
}
