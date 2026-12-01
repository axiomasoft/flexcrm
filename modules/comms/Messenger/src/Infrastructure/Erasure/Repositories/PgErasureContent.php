<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Erasure\Repositories;

use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\{MessageId, PurgeMessage};
use Chatom\Spaces\Data\SpaceId;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Messenger\Application\Erasure\Services\SubjectErasureOrchestrator;
use Illuminate\Database\Connection;
use SocKit\Support\Data\ActorRef;

final readonly class PgErasureContent
{
    private const array SPACES = [
        ['chatom_msg', 'default', 'msg_channel_scopes'],
        ['chatom_ent', 'entity_discussions', 'msg_entity_channels'],
        ['chatom_omni', 'omnichannel', 'msg_omnichannel_bindings'],
    ];

    private const array DERIVED = [
        ['comms.msg_member_watermarks', 'user_id'],
        ['comms.msg_thread_subscriptions', 'user_id'],
        ['comms.msg_entity_subscriptions', 'user_id'],
        ['comms.msg_search_index', 'sender_id'],
        ['social.feed_post_mentions', 'target_id'],
        ['social.feed_announcements_ack', 'user_id'],
        ['social.feed_announcement_targets', 'user_id'],
        ['social.feed_poll_participation', 'user_id'],
        ['social.feed_poll_public_votes', 'user_id'],
        ['audit.ntf_notifications', 'recipient_id'],
        ['audit.ntf_preferences', 'user_id'],
        ['audit.ntf_realtime_delivery_intents', 'recipient_id'],
        ['comms.msg_realtime_publish_intents', 'recipient_id'],
    ];

    private const array CHATOM_DERIVED = [
        ['mentions', 'actor', 'message_id', false],
        ['reactions', 'actor', 'message_id', false],
        ['pins', 'pinned_by', 'message_id', false],
        ['message_hides', 'actor', 'message_id', false],
        ['receipts', 'actor', 'resource_id', true],
    ];

    public function __construct(private Connection $db, private Messages $messages) {}

    public function content(ScopeContext $scope, array $job, int $limit): ?array
    {
        $step = $job['checkpoint']['step'] ?? 0;

        return TenantSqlTransaction::run($this->db, $this->erasureScope($scope, $job), function () use ($scope, $job, $limit, $step): ?array {
            $count = match ($step) {
                0 => $this->attachments($scope, $job, $limit),
                1, 2, 3 => $this->messages($scope, $job, $limit, self::SPACES[$step - 1]),
                4 => $job['subject_type'] === 'user' ? $this->posts($scope, $job, $limit) : 0,
            };

            return $count === $limit ? ['step' => $step] : ($step === 4 ? null : ['step' => $step + 1]);
        });
    }

    public function derived(ScopeContext $scope, array $job, int $limit): ?array
    {
        $step = $job['checkpoint']['step'] ?? 0;
        $count = TenantSqlTransaction::run($this->db, $this->erasureScope($scope, $job), function () use ($scope, $job, $limit, $step): int {
            if ($step < count(self::SPACES) * count(self::CHATOM_DERIVED)) {
                $space = self::SPACES[intdiv($step, count(self::CHATOM_DERIVED))];
                $target = self::CHATOM_DERIVED[$step % count(self::CHATOM_DERIVED)];

                return $this->chatomDerived($scope, $job, $limit, $space, $target);
            }
            if ($job['subject_type'] !== 'user') {
                return 0;
            }
            [$table, $column] = self::DERIVED[$step - count(self::SPACES) * count(self::CHATOM_DERIVED)];

            return $this->db->delete(
                "DELETE FROM {$table} WHERE ctid IN (SELECT ctid FROM {$table} WHERE company_id = ? AND {$column} = ? LIMIT ?)",
                [$scope->scopeId, $job['subject_id'], $limit],
            );
        });
        $steps = count(self::DERIVED) + count(self::SPACES) * count(self::CHATOM_DERIVED);

        return $count === $limit ? ['step' => $step] : ($step + 1 < $steps ? ['step' => $step + 1] : null);
    }

    private function erasureScope(ScopeContext $scope, array $job): ScopeContext
    {
        if (!$scope->scopeMode->isSystem() || $this->db->getConfig('username') !== 'comms_social_worker') {
            throw new \LogicException('Erasure content requires a scoped worker lease.');
        }

        return new ScopeContext('flexcrm', $scope->accountId, $scope->incarnation, $scope->scopeId, $scope->scopeMode,
            [], $scope->actorId, null, $scope->searchPath,
            ['comms.erasure_job' => $job['id'], 'comms.erasure_lease' => $job['lease_token']],
            scopeGucNoun: 'company', binding: $scope->binding, statementTimeoutMs: $scope->statementTimeoutMs);
    }

    private function chatomDerived(ScopeContext $scope, array $job, int $limit, array $space, array $target): int
    {
        [$prefix, , $channels] = $space;
        [$suffix, $actor, $message, $receipt] = $target;
        $table = "comms.{$prefix}_{$suffix}";
        $resource = $receipt ? "AND d.resource_type = 'message'" : '';
        $messageId = $receipt ? 'm.id::text' : 'm.id';

        return $this->db->delete(<<<SQL
            DELETE FROM {$table} WHERE ctid IN (
                SELECT d.ctid FROM {$table} d JOIN comms.{$prefix}_messages m ON {$messageId} = d.{$message}
                JOIN comms.{$channels} c ON c.chatom_channel_id = m.channel_id
                WHERE c.company_id = ? AND d.{$actor}_type = ? AND d.{$actor}_id = ? {$resource}
                LIMIT ?
            )
            SQL, [$scope->scopeId, $job['subject_type'], $job['subject_id'], $limit]);
    }

    private function attachments(ScopeContext $scope, array $job, int $limit): int
    {
        if ($job['subject_type'] !== 'user') {
            return 0;
        }
        $ids = $this->db->table('comms.msg_attachment_intents')->where('company_id', $scope->scopeId)
            ->where('actor_id', $job['subject_id'])->orderBy('id')->limit($limit)->lock('FOR UPDATE NOWAIT')->get(['id', 'pointer', 'state']);
        $holds = array_column($job['held_artifacts'], 'node_id');
        foreach ($ids as $intent) {
            $id = $intent->id;
            if (in_array($intent->state, ['submitting', 'uncertain'], true)) {
                throw new \RuntimeException('Attachment custody is still unsettled.');
            }
            $node = explode(':', $intent->pointer ?? '')[2] ?? null;
            $this->db->table('comms.chatom_msg_attachments')->where('id', $id)->delete();
            // The File cell retains held blobs. Keep the custody record and anonymize its uploader.
            $query = $this->db->table('comms.msg_attachment_intents')->where('id', $id);
            if (in_array($node, $holds, true)) {
                $query->update(['actor_id' => SubjectErasureOrchestrator::DELETED_USER, 'waveform' => null]);
            } else {
                $query->delete();
            }
        }

        return $ids->count();
    }

    private function messages(ScopeContext $scope, array $job, int $limit, array $space): int
    {
        [$prefix, $name, $channels] = $space;
        $table = "comms.{$prefix}_messages";
        $ids = $this->db->table($table.' as m')->join('comms.'.$channels.' as c', 'c.chatom_channel_id', '=', 'm.channel_id')
            ->where('c.company_id', $scope->scopeId)->where('m.sender_type', $job['subject_type'])
            ->where('m.sender_id', $job['subject_id'])->orderBy('m.id')->limit($limit)->pluck('m.id');
        foreach ($ids as $id) {
            if ($job['erasure_mode'] === 'full_purge') {
                $this->messages->purge(new PurgeMessage(new MessageId($id), new SpaceId($name)));
            } else {
                $this->db->table($table)->where('id', $id)->update([
                    'sender_type' => 'user', 'sender_id' => SubjectErasureOrchestrator::DELETED_USER,
                ]);
            }
        }

        return $ids->count();
    }

    private function posts(ScopeContext $scope, array $job, int $limit): int
    {
        $postIds = $this->db->table('social.feed_post_meta')->where('company_id', $scope->scopeId)
            ->where('author_id', $job['subject_id'])->orderBy('post_id')->limit($limit)->pluck('post_id');
        $sentinel = SubjectErasureOrchestrator::DELETED_USER;
        $author = (new ActorRef('user', $job['subject_id']))->toWire();
        $anonymous = (new ActorRef('user', $sentinel))->toWire();
        foreach ($postIds as $postId) {
            $vendorId = $this->db->table('social.feed_backend_bindings')->where('entity_kind', 'post')
                ->where('canonical_id', $postId)->where('company_id', $scope->scopeId)->where('driver', 'sockit')->value('external_id') ?? $postId;
            $this->eraseVendorPost($scope, $vendorId, $author, $anonymous);
            $this->db->table('social.feed_post_meta')->where('post_id', $postId)->update(['author_id' => $sentinel]);
            $this->db->table('social.feed_stream_entries')->where('post_id', $postId)->update([
                'author_id' => $sentinel, 'title' => '', 'body_plain' => null, 'body_document' => null, 'is_erased' => true,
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
