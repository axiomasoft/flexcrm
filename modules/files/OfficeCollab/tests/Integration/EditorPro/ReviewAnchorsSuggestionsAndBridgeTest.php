<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests\EditorPro;

use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\OfficeCollab\Application\Review\Actions\CreateAnchoredCommentAction;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewComments;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewSuggestions;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\EditorProTables;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Str;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\EditorPro\Review\Data\CommentAnchorInput;
use Vaulter\EditorPro\Review\Data\TextSuggestionInput;
use Vaulter\EditorPro\Review\Enums\SelectorKind;

require_once __DIR__.'/EditorProDatabaseTestCase.php';

final class ReviewAnchorsSuggestionsAndBridgeTest extends EditorProDatabaseTestCase
{
    public function testCommenterProposesEditorDecidesAndBridgeContainsOnlyTheAllowedFields(): void
    {
        $company = (string) Str::uuid7();
        $commenter = FilesTestScope::forCompany($company, self::COMMENTER);
        $editor = FilesTestScope::forCompany($company, self::EDITOR);
        ['node' => $node, 'document' => $document] = $this->seedDocument($commenter);
        $db = $this->runtimeConnection();
        $tx = $this->app->make(OfficeFilesTransactionContext::class);
        $published = [];
        $db->listen(static function (QueryExecuted $query) use (&$published): void {
            if (str_contains($query->sql, 'publish_event_v1')) {
                $published[] = $query->bindings;
            }
        });

        $actor = $this->actor();
        $comments = $this->app->make(CreateAnchoredCommentAction::class);
        $input = new CommentAnchorInput(0, 0, self::SCHEMA, self::BLOCK, SelectorKind::SnapshotUtf16,
            ['from_utf16' => 0, 'to_utf16' => 6], 'Editor');
        $comment = $comments->execute($commenter, $actor, $node, 'fixture-comment', 'Private comment body', $input);
        $replay = $comments->execute($commenter, $actor, $node, 'fixture-comment', 'Private comment body', $input);
        self::assertNotNull($comment->anchor);
        self::assertSame($comment->anchor->id, $replay->anchor?->id);
        $archived = $this->app->make(ReviewComments::class)->setArchived(
            $commenter, $actor, $node, $comment->comment->id, $comment->comment->version, true,
        );
        self::assertTrue($archived->isArchived());

        $suggestions = $this->app->make(ReviewSuggestions::class);
        $id = (string) Str::uuid7();
        $proposed = $suggestions->propose($commenter, $actor, $node,
            new TextSuggestionInput($id, $id, 0, 0, self::SCHEMA, self::BLOCK, 0, 6, 'Editor', 'Private replacement'));
        self::assertSame('open', $proposed->state);
        $command = (string) Str::uuid7();
        try {
            $suggestions->decide($commenter, $actor, $node, $id, 0, $proposed->version, $command, true);
            self::fail('Comment permission must never authorize accepting a suggestion.');
        } catch (PermissionDeniedException $failure) {
            self::assertSame(403, $failure->httpStatus());
        }
        $accepted = $suggestions->decide($editor, $actor, $node, $id, 0, $proposed->version, $command, true);
        self::assertSame('accepted', $accepted->state);

        self::assertCount(2, $published);
        foreach ([
            ['vaulter.node.comment_created', $comment->anchor->id],
            ['vaulter.node.suggestion_decided', $id],
        ] as $index => [$event, $anchor]) {
            $bindings = $published[$index];
            self::assertContains($event, $bindings);
            $payload = self::bridgePayload($bindings);
            self::assertSame(['actor_id', 'anchor_id', 'excerpt_hash', 'node_id'], array_keys($payload));
            self::assertSame(FilesTestScope::ACTOR, $payload['actor_id']);
            self::assertSame($anchor, $payload['anchor_id']);
            self::assertSame($node, $payload['node_id']);
            self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $payload['excerpt_hash']);
        }

        $tx->run($db, $editor, static function (Connection $scoped) use ($document): void {
            self::assertSame(1, $scoped->table('files.v_document_comment_anchors')->where('document_id', $document)->count());
            self::assertSame(1, $scoped->table('files.v_document_suggestions')->where('document_id', $document)->count());
            self::assertSame(1, $scoped->table('files.v_document_comment_states')->count());
        });
        $tx->run($db, FilesTestScope::forCompany((string) Str::uuid7(), self::EDITOR), static function (Connection $scoped): void {
            self::assertSame('office_files_runtime', $scoped->scalar('SELECT current_user'));
            foreach (array_keys(EditorProTables::PARENTS) as $table) {
                self::assertSame(0, $scoped->table('files.'.$table)->count(), $table);
            }
        });
    }

    /** @param list<mixed> $bindings
     *  @return array<string, string>
     */
    private static function bridgePayload(array $bindings): array
    {
        foreach ($bindings as $binding) {
            if (is_string($binding) && str_starts_with($binding, '{"actor_id"')) {
                return json_decode($binding, true, flags: JSON_THROW_ON_ERROR);
            }
        }

        self::fail('The OutboxWriter did not publish the bridge payload.');
    }
}
