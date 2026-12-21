<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Services;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\PgPostPublishIntentRepository;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\PublicationSnapshotCipher;
use Illuminate\Database\ConnectionResolverInterface;
use LogicException;
use Ramsey\Uuid\Uuid;

/**
 * Coordinates durable publication intent creation outside any SocKit call.
 *
 * HTTP persists only the encrypted intent; FeedPublicationWorker performs
 * SocKit creation/lookup and host projection commit.
 */
final readonly class PostPublishCoordinator
{
    public function __construct(
        private FeedTransaction $transaction,
        private PgPostPublishIntentRepository $intents,
        private PublicationSnapshotCipher $cipher,
        private ?ConnectionResolverInterface $connections = null,
    ) {}

    /**
     * @param list<array{subject_company_id:string,subject_type:string,subject_id:string}> $subjects
     * @return array{operation_id:string,post_id:string,state:string,status_url:string}
     */
    public function enqueue(
        FeedAccess $access,
        FeedPost $post,
        string $idempotencyKey,
        array $subjects = [],
    ): array {
        if ($this->connections !== null && $this->connections->connection('pgsql')->transactionLevel() !== 0) {
            throw new LogicException('PostPublishCoordinator::enqueue() must run outside any open database transaction.');
        }

        $key = trim($idempotencyKey);
        if ($key === '' || strlen($key) > 128) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_idempotency_key', 'Idempotency key must be 1..128 characters.');
        }

        $originCompanyId = $access->scope->scopeId;
        if ($originCompanyId === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.access_denied', 'Active company is required to publish.');
        }

        $targetCompanyId = $post->company($access);
        $operationId = Uuid::uuid7()->toString();

        $canonicalInput = [
            'kind' => $post->kind,
            'title' => $post->title,
            'body' => $post->body,
            'surface' => $post->surface,
            'target' => $post->target,
            'department_path' => $post->departmentPath,
            'requires_ack' => $post->requiresAck,
            'applicable_to_new_hires' => $post->applicableToNewHires,
            'ack_deadline_at' => $post->ackDeadline?->format(DATE_ATOM),
            'pinned_until' => $post->pinnedUntil?->format(DATE_ATOM),
            'subjects' => $subjects,
        ];
        $inputDigestHex = hash('sha256', json_encode($canonicalInput, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $snapshotPayload = [
            'post' => $canonicalInput,
            'origin_company_id' => $originCompanyId,
            'company_id' => $targetCompanyId,
            'scope_mode' => $access->scope->scopeMode->value,
            'visible_company_ids' => $access->scope->visibleScopeIds,
            'active_role_id' => $access->scope->activeRoleId,
            'active_role_slug' => $access->scope->activeRoleSlug,
            'capabilities' => $access->capabilities,
        ];

        // Encrypt snapshot before opening the database transaction.
        $encrypted = $this->cipher->encrypt(
            payload: $snapshotPayload,
            accountId: $access->scope->accountId,
            originCompanyId: $originCompanyId,
            companyId: $targetCompanyId,
            actorId: $access->actorId(),
            idempotencyKey: $key,
            postId: $post->id,
            inputDigestHex: $inputDigestHex,
        );

        $saved = $this->transaction->run($access->scope, function () use (
            $access,
            $targetCompanyId,
            $key,
            $post,
            $inputDigestHex,
            $encrypted,
            $operationId,
        ): array {
            $this->intents->bindPublicationContext(
                $access->scope->binding->incarnation,
                $access->scope->binding->recoveryGeneration,
            );

            return $this->intents->enqueue(
                companyId: $targetCompanyId,
                idempotencyKey: $key,
                postId: $post->id,
                inputDigestHex: $inputDigestHex,
                ciphertext: $encrypted['ciphertext'],
                keyVersion: $encrypted['key_version'],
                operationId: $operationId,
                surfaceKind: $post->surface,
                surfaceTargetId: $post->target,
                departmentPath: $post->departmentPath,
            );
        });

        return [
            'operation_id' => $saved['operation_id'],
            'post_id' => $saved['post_id'],
            'state' => $saved['state'],
            'status_url' => '/api/v1/feed/posts/publish-status/'.$saved['operation_id'],
        ];
    }
}
