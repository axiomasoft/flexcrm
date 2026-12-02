<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Erasure;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Feed\Domain\Contracts\FeedSubjectErasure;
use Illuminate\Database\ConnectionInterface;
use LogicException;
use RuntimeException;
use SocKit\Support\Data\ActorRef;

final readonly class LocalFeedSubjectErasure implements FeedSubjectErasure
{
    public const string DELETED_USER = '00000000-0000-7000-8000-000000000001';

    /** @var list<string> */
    private const array REQUIRED_RELATIONS = [
        'social.sck_posts',
        'social.sck_post_revisions',
        'social.feed_post_meta',
        'social.feed_stream_entries',
        'social.feed_post_mentions',
        'social.feed_announcements_ack',
        'social.feed_announcement_targets',
        'social.feed_poll_participation',
        'social.feed_poll_public_votes',
    ];

    /** @var list<array{0: string, 1: string}> */
    private const array DERIVED_TABLES = [
        ['social.feed_post_mentions', 'target_id'],
        ['social.feed_announcements_ack', 'user_id'],
        ['social.feed_announcement_targets', 'user_id'],
        ['social.feed_poll_participation', 'user_id'],
        ['social.feed_poll_public_votes', 'user_id'],
    ];

    public function __construct(private ConnectionInterface $db) {}

    public function verifyInventory(ScopeContext $scope): void
    {
        TenantSqlTransaction::readOnly($this->db, $scope, function (): void {
            foreach (self::REQUIRED_RELATIONS as $relation) {
                if ($this->db->scalar("SELECT COALESCE(has_table_privilege(to_regclass(?), 'SELECT'), false)", [$relation], false) !== true) {
                    throw new RuntimeException('A Feed erasure relation is unavailable.');
                }
            }
        });
    }

    public function purgeBatch(
        ScopeContext $scope,
        string $erasureJobId,
        string $subjectId,
        string $subjectType,
        string $erasureMode,
        string $leaseToken,
        array $heldArtifacts,
        array $checkpoint,
        int $batchSize,
    ): ?array {
        if ($subjectType !== 'user') {
            return null;
        }

        $step = (int) ($checkpoint['step'] ?? 0);
        $maxStep = count(self::DERIVED_TABLES);

        return TenantSqlTransaction::run(
            $this->db,
            $this->erasureScope($scope, $erasureJobId, $leaseToken),
            function () use ($scope, $subjectId, $step, $maxStep, $batchSize): ?array {
                if ($step === 0) {
                    $count = $this->erasePosts($scope, $subjectId, $batchSize);

                    return $count === $batchSize ? ['step' => 0] : ['step' => 1];
                }

                [$table, $column] = self::DERIVED_TABLES[$step - 1];
                $count = $this->db->delete(
                    "DELETE FROM {$table} WHERE ctid IN (SELECT ctid FROM {$table} WHERE company_id = ? AND {$column} = ? LIMIT ?)",
                    [$scope->scopeId, $subjectId, $batchSize],
                );

                return $count === $batchSize
                    ? ['step' => $step]
                    : ($step < $maxStep ? ['step' => $step + 1] : null);
            },
        );
    }

    private function erasureScope(ScopeContext $scope, string $jobId, string $leaseToken): ScopeContext
    {
        if (!$scope->scopeMode->isSystem() || !in_array($this->db->getConfig('username'), ['feed_worker', 'comms_social_worker'], true)) {
            throw new LogicException('Feed erasure requires a scoped worker lease.');
        }

        return new ScopeContext(
            'flexcrm',
            $scope->accountId,
            $scope->incarnation,
            $scope->scopeId,
            $scope->scopeMode,
            [],
            $scope->actorId,
            null,
            $scope->searchPath,
            [
                'audit.erasure_job' => $jobId,
                'audit.erasure_lease' => $leaseToken,
                'comms.erasure_job' => $jobId,
                'comms.erasure_lease' => $leaseToken,
            ],
            scopeGucNoun: 'company',
            binding: $scope->binding,
            statementTimeoutMs: $scope->statementTimeoutMs,
        );
    }

    private function erasePosts(ScopeContext $scope, string $subjectId, int $limit): int
    {
        $postIds = $this->db->table('social.feed_post_meta')
            ->where('company_id', $scope->scopeId)
            ->where('author_id', $subjectId)
            ->orderBy('post_id')
            ->limit($limit)
            ->pluck('post_id');
        $author = (new ActorRef('user', $subjectId))->toWire();
        $anonymous = (new ActorRef('user', self::DELETED_USER))->toWire();

        foreach ($postIds as $postId) {
            $vendorId = $this->db->table('social.feed_backend_bindings')
                ->where('entity_kind', 'post')
                ->where('canonical_id', $postId)
                ->where('company_id', $scope->scopeId)
                ->where('driver', 'sockit')
                ->value('external_id') ?? $postId;

            $this->eraseVendorPost($scope, (string) $vendorId, $author, $anonymous);
            $this->db->table('social.feed_post_meta')->where('post_id', $postId)->update(['author_id' => self::DELETED_USER]);
            $this->db->table('social.feed_stream_entries')->where('post_id', $postId)->update([
                'author_id' => self::DELETED_USER,
                'title' => '',
                'body_plain' => null,
                'body_document' => null,
                'is_erased' => true,
            ]);
        }

        return $postIds->count();
    }

    private function eraseVendorPost(ScopeContext $scope, string $id, string $author, string $anonymous): void
    {
        $this->db->update(<<<'SQL'
            WITH erased AS (
                UPDATE social.sck_posts SET body = NULL, media_refs = '[]', author_ref = ?,
                    content_state = 'erased', visibility = 'deleted', erased_at = COALESCE(erased_at, statement_timestamp()),
                    revision = revision + 1, privacy_revision = revision + 1, safety_generation = revision + 1, updated_at = statement_timestamp()
                WHERE id = ? AND author_ref = ? AND split_part(host_key, ':', 1) = ?
                RETURNING id, revision, privacy_revision, audience,
                    publication_state, visibility, content_state, body_format
            ), redacted AS (
                UPDATE social.sck_post_revisions r SET body = NULL, media_refs = '[]', reason = NULL,
                    actor_ref = CASE WHEN r.actor_ref = ? THEN ? ELSE r.actor_ref END
                FROM erased e WHERE r.post_id = e.id
            )
            INSERT INTO social.sck_post_revisions (id, post_id, revision, privacy_revision, actor_ref, action,
                audience, publication_state, visibility, content_state, body_format, media_refs, created_at)
            SELECT pg_catalog.uuidv7(), id, revision, privacy_revision, ?, 'erase',
                audience, publication_state, visibility, content_state, body_format, '[]', statement_timestamp() FROM erased
            SQL, [$anonymous, $id, $author, $scope->scopeId, $author, $anonymous, $anonymous]);
    }
}
