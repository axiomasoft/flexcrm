<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Outbox;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\{ScopeContext, ScopeMode};
use FlexCrm\Modules\Feed\Application\Ports\{FeedEvents, FeedPublication, FeedTransaction};
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Domain\ValueObjects\FeedRichDocument;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\{FeedDatabase, PgPostPublishIntentRepository};
use FlexCrm\Modules\Feed\Infrastructure\SocKit\{
    EnsureFeedSurface,
    FeedPanelProvider,
    PublicationSnapshotCipher,
    SocKitPostStore,
};
use SocKit\Panels\Data\PanelId;
use SocKit\Support\Data\HostEntityRef;
use SocKit\Surfaces\Data\{Incarnation, SurfaceKindId, SurfaceRef};
use Throwable;

/**
 * Delegated worker that claims pending/uncertain feed.publication_intents,
 * executes SocKit lookup/create outside DB transactions, and commits the host
 * projection, subjects, announcement targets, outbox event, and intent completion
 * in a single transaction.
 */
final readonly class FeedPublicationWorker
{
    public function __construct(
        private FeedTransaction $transaction,
        private FeedDatabase $database,
        private PgPostPublishIntentRepository $intents,
        private PublicationSnapshotCipher $cipher,
        private EnsureFeedSurface $ensureSurface,
        private SocKitPostStore $store,
        private FeedPublication $publication,
        private FeedEvents $events,
    ) {}

    public function processNext(ScopeContext $workerScope, int $leaseSeconds = 30): bool
    {
        $intent = $this->transaction->run($workerScope, fn (): ?array => $this->intents->claimNext($leaseSeconds));
        if ($intent === null) {
            return false;
        }

        $intentId = (string) $intent['id'];
        $leaseToken = (string) $intent['lease_token'];
        $fencingToken = (int) $intent['fencing_token'];
        $accountId = (string) $intent['account_id'];
        $originCompanyId = (string) $intent['origin_company_id'];
        $companyId = $intent['company_id'] !== null ? (string) $intent['company_id'] : null;
        $actorId = (string) $intent['actor_id'];
        $idempotencyKey = (string) $intent['idempotency_key'];
        $postId = (string) $intent['post_id'];
        $inputDigestHex = (string) $intent['input_digest_hex'];

        try {
            $ciphertext = hex2bin((string) $intent['payload_ciphertext_hex']);
            if ($ciphertext === false) {
                throw new \RuntimeException('Invalid hex ciphertext.');
            }
            $snapshot = $this->cipher->decrypt(
                ciphertext: $ciphertext,
                keyVersion: (string) $intent['payload_key_version'],
                accountId: $accountId,
                originCompanyId: $originCompanyId,
                companyId: $companyId,
                actorId: $actorId,
                idempotencyKey: $idempotencyKey,
                postId: $postId,
                inputDigestHex: $inputDigestHex,
            );

            $postData = $snapshot['post'] ?? [];
            $post = new FeedPost(
                id: $postId,
                kind: (string) ($postData['kind'] ?? 'post'),
                title: (string) ($postData['title'] ?? ''),
                body: isset($postData['body']) ? (string) $postData['body'] : null,
                surface: (string) $intent['surface_kind'],
                target: (string) $intent['surface_target_id'],
                departmentPath: $intent['department_path'] !== null ? (string) $intent['department_path'] : null,
                requiresAck: (bool) ($postData['requires_ack'] ?? false),
                applicableToNewHires: (bool) ($postData['applicable_to_new_hires'] ?? false),
                ackDeadline: isset($postData['ack_deadline_at']) ? new DateTimeImmutable((string) $postData['ack_deadline_at']) : null,
                pinnedUntil: isset($postData['pinned_until']) ? new DateTimeImmutable((string) $postData['pinned_until']) : null,
            );
            $subjects = is_array($postData['subjects'] ?? null) ? $postData['subjects'] : [];

            $accessScope = new ScopeContext(
                accountId: $accountId,
                incarnation: $workerScope->incarnation,
                scopeId: $originCompanyId,
                scopeMode: $companyId === null ? ScopeMode::HoldingAll : ScopeMode::Scoped,
                visibleScopeIds: is_array($snapshot['visible_company_ids'] ?? null)
                    ? $snapshot['visible_company_ids']
                    : [$originCompanyId],
                actorId: $actorId,
                activeRoleId: (string) ($snapshot['active_role_id'] ?? $workerScope->activeRoleId ?? ''),
                activeRoleSlug: (string) ($snapshot['active_role_slug'] ?? $workerScope->activeRoleSlug ?? ''),
                searchPath: $workerScope->searchPath,
                verifyBinding: $workerScope->verifyBinding,
                binding: $workerScope->binding,
                gucPrefix: $workerScope->gucPrefix,
                scopeGucNoun: $workerScope->scopeGucNoun,
            );
            $access = new FeedAccess($accessScope, is_array($snapshot['capabilities'] ?? null) ? $snapshot['capabilities'] : []);

            // Ensure surface exists outside any DB transaction.
            $surfaceRef = $this->surfaceRef($originCompanyId, $post);
            $provisionKey = $post->surface === 'dept.feed' ? 'dept-provision:'.$post->target : null;
            $this->ensureSurface->ensureLive($surfaceRef, $provisionKey);

            // Recovery-safe SocKit lookup before publish (outside DB transaction).
            $packagePostId = $this->store->lookup($access, $post);
            if ($packagePostId === null) {
                $packagePostId = $this->store->publish($access, $post);
            }

            $document = $post->body === null ? null : FeedRichDocument::fromPlainText($post->body)->toArray();

            // Atomic host commit + subject links + announcement targets + outbox event + intent completion.
            $this->transaction->run($accessScope, function () use (
                $access,
                $post,
                $packagePostId,
                $document,
                $subjects,
                $intentId,
                $leaseToken,
                $fencingToken,
            ): void {
                $this->database->connection()->select("SELECT set_config('feed.publication_package_post_id', ?, true)", [$packagePostId]);
                $this->publication->add($access, $post, $this->store->driver(), $packagePostId, $document);
                if ($subjects !== []) {
                    $this->publication->addSubjects($access, $post, $subjects);
                }
                if ($post->requiresAck) {
                    $this->publication->enrollTargets($post->id);
                }
                $this->events->published($access, $post);
                $this->intents->complete($intentId, $leaseToken, $fencingToken, 'published', $packagePostId);
            });
        } catch (Throwable $e) {
            $this->transaction->run($workerScope, function () use ($intentId, $leaseToken, $fencingToken, $e): void {
                $errorCode = substr(preg_replace('/[^A-Za-z0-9._:-]/', '_', $e->getMessage()) ?: 'publication_error', 0, 96);
                $this->intents->complete($intentId, $leaseToken, $fencingToken, 'uncertain', null, $errorCode);
            });
        }

        return true;
    }

    private function surfaceRef(string $originCompanyId, FeedPost $post): SurfaceRef
    {
        return match ($post->surface) {
            'company.feed' => new SurfaceRef(
                new PanelId(FeedPanelProvider::ID),
                new SurfaceKindId($post->requiresAck ? 'flexcrm.announcements' : 'flexcrm.company-feed'),
                new HostEntityRef('company', $post->target),
                new Incarnation(1),
            ),
            'dept.feed' => new SurfaceRef(
                new PanelId(FeedPanelProvider::ID),
                new SurfaceKindId('flexcrm.department-feed'),
                new HostEntityRef('department', $post->target),
                new Incarnation(1),
            ),
            'group.feed' => new SurfaceRef(
                new PanelId(FeedPanelProvider::ID),
                new SurfaceKindId('flexcrm.group-feed'),
                new HostEntityRef('group', $originCompanyId.':'.$post->target),
                new Incarnation(1),
            ),
            'holding.feed' => new SurfaceRef(
                new PanelId(FeedPanelProvider::ID),
                new SurfaceKindId('flexcrm.holding-feed'),
                new HostEntityRef('holding', $post->target),
                new Incarnation(1),
            ),
        };
    }
}
