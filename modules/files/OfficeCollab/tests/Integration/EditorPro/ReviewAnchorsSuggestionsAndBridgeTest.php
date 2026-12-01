<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests\EditorPro;

use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\OfficeCollab\Application\Review\Actions\CreateAnchoredCommentAction;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewComments;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewSuggestions;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\EditorProTables;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\HubCollaborationDispatch;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Vaulter\Collaboration\CollaborationCall;
use Vaulter\Collaboration\Configuration\CollaborationOptions;
use Vaulter\Collaboration\Data\RoomRef;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubCommandController;
use Vaulter\Collaboration\Http\Middleware\ResolveCollaborationCall;
use Vaulter\Collaboration\Http\Support\HubProtocol;
use Vaulter\Collaboration\Persistence\CommandJournal;
use Vaulter\Collaboration\Revocation\PermissionVersion;
use Vaulter\Collaboration\RoomOwnership;
use Vaulter\Documents\State\CollaborativeState;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\EditorPro\Review\Data\CommentAnchorInput;
use Vaulter\EditorPro\Review\Data\TextSuggestionInput;
use Vaulter\EditorPro\Review\Enums\SelectorKind;
use Vaulter\ValueObjects\Access\ActorRef;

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

    public function testJournalSettlementPublishesOnceAndListingNeverLocksOrWrites(): void
    {
        $company = (string) Str::uuid7();
        $editor = FilesTestScope::forCompany($company, self::EDITOR);
        $reader = FilesTestScope::forCompany($company, self::COMMENTER);
        ['node' => $node, 'document' => $document, 'drive' => $drive] = $this->seedDocument($editor);
        $actor = $this->actor();
        $db = $this->runtimeConnection();
        $tx = $this->app->make(OfficeFilesTransactionContext::class);
        $suggestions = $this->app->make(ReviewSuggestions::class);
        $id = (string) Str::uuid7();
        $proposed = $suggestions->propose($editor, $actor, $node,
            new TextSuggestionInput($id, $id, 0, 0, self::SCHEMA, self::BLOCK, 0, 6, 'Editor', 'Replacement'));

        $owner = (string) Str::uuid7();
        $state = $this->app->make(CollaborativeState::class);
        $rooms = $this->app->make(RoomOwnership::class);
        $head = $tx->run($db, $editor, static function (Connection $scoped) use ($document, $node, $owner, $state, $rooms) {
            $scoped->table('files.v_documents')->where('id', $document)->update(['write_mode' => 'journal']);
            $scoped->table('files.v_document_sync_states')->insert([
                'document_id' => $document, 'collab_protocol' => 'yjs', 'collab_state_format' => 'yjs-update-v1',
            ]);
            $locked = $state->lock($node);
            $rooms->selectProfile($locked, strict: true);

            return $rooms->acquire($locked, $owner);
        });
        $this->app['request']->attributes->set(HubCollaborationDispatch::DRAIN_CHECKED, true);
        $pending = $suggestions->decide($editor, $actor, $node, $id, 0, $proposed->version, (string) Str::uuid7(), false);
        self::assertTrue($pending->isPendingJournal());

        $queries = [];
        $db->listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });
        $page = $suggestions->page($reader, $actor, $node, new ListOptions());
        self::assertSame($id, $page->items[0]->id);
        self::assertTrue($page->items[0]->isPendingJournal());
        self::assertDoesNotMatchRegularExpression('/\b(for update|pg_try_advisory_xact_lock)\b|^(insert|update|delete)\b/m', implode("\n", $queries));

        $journal = $this->app->make(CommandJournal::class);
        $command = $tx->run($db, $editor, static fn () => $journal->next($state->lock($node)));
        self::assertNotNull($command);
        $protocol = $this->app->make(CollaborationOptions::class);
        $call = new CollaborationCall($protocol->room($drive, $node, 0), new RoomRef($drive, $node, 0),
            new ActorRef('org_user', FilesTestScope::ACTOR), 'yjs/2', 'yjs-update-v1', 'rw', self::SCHEMA, $company,
            new PermissionVersion(0, 0), (string) Str::uuid7(), time() + 60, 'strict');
        $request = Request::create('/settle', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'kind' => 'commit', 'id' => $command['id'], 'fingerprint' => $command['fingerprint'],
            'owner_id' => $owner, 'owner_fence' => $head->ownerFence, 'generation' => 0, 'base_seq' => $head->headSeq,
            'updates' => [], 'evidence' => ['ranges' => []],
        ], JSON_THROW_ON_ERROR));
        $request->headers->set(HubProtocol::HEADER, (string) HubProtocol::VERSION);
        $route = (new Route('POST', '/settle', []))->name('vaulter.v1.collaboration.hub.commands.settle');
        $request->setRouteResolver(static fn () => $route);
        $request->attributes->set(ResolveCollaborationCall::ATTRIBUTE, $call);
        $controller = $this->app->make(HubCommandController::class);
        for ($replay = 0; $replay < 2; $replay++) {
            $response = $tx->run($db, $editor, static fn () => $controller($request));
            self::assertSame('committed', $response->getData(true)['state']);
        }

        self::assertCount(1, array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'publish_event_v1')));
        $settled = $suggestions->page($reader, $actor, $node, new ListOptions())->items[0];
        self::assertSame('rejected', $settled->state);
        self::assertFalse($settled->isPendingJournal());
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
