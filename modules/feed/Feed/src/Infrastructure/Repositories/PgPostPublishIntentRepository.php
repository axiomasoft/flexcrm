<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use Illuminate\Database\QueryException;

/**
 * Durable repository for feed.publication_intents using the SQL API
 * introduced in 2026_12_18_001051_expand_post_subjects.
 */
final readonly class PgPostPublishIntentRepository
{
    public function __construct(private FeedDatabase $database) {}

    public function bindPublicationContext(string $incarnation, string $recoveryGeneration): void
    {
        $this->database->connection()->selectOne(
            "SELECT set_config('feed.publication_incarnation', ?, true), set_config('feed.publication_recovery_generation', ?, true)",
            [$incarnation, $recoveryGeneration],
            false,
        );
    }

    /**
     * @return array{operation_id:string,post_id:string,state:string}
     */
    public function enqueue(
        ?string $companyId,
        string $idempotencyKey,
        string $postId,
        string $inputDigestHex,
        string $ciphertext,
        string $keyVersion,
        string $operationId,
        string $surfaceKind,
        string $surfaceTargetId,
        ?string $departmentPath,
    ): array {
        try {
            $row = $this->database->connection()->selectOne(
                <<<'SQL'
                SELECT operation_id, post_id, state
                FROM feed.enqueue_publication_intent_v1(
                    ?::uuid,
                    ?::varchar,
                    ?::uuid,
                    decode(?, 'hex'),
                    decode(?, 'hex'),
                    ?::varchar,
                    ?::uuid,
                    ?::text,
                    ?::uuid,
                    ?::ext.ltree
                )
                SQL,
                [
                    $companyId,
                    $idempotencyKey,
                    $postId,
                    $inputDigestHex,
                    bin2hex($ciphertext),
                    $keyVersion,
                    $operationId,
                    $surfaceKind,
                    $surfaceTargetId,
                    $departmentPath,
                ],
                false,
            );
        } catch (QueryException $e) {
            $sqlState = $e->errorInfo[0] ?? '';
            if ($sqlState === '22023') {
                throw new DomainProblem(ProblemCategory::Conflict, 'feed.idempotency_conflict', 'Idempotency key reused with a different publication payload.');
            }
            if ($sqlState === '55P03') {
                throw new DomainProblem(ProblemCategory::Conflict, 'feed.publication_in_progress', 'Publication with this idempotency key is already in progress.');
            }
            if ($sqlState === '42501') {
                throw new DomainProblem(ProblemCategory::Authorization, 'feed.access_denied', 'Publication context denied.');
            }
            throw $e;
        }

        if ($row === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.intent_enqueue_failed', 'Failed to enqueue publication intent.');
        }

        return [
            'operation_id' => (string) $row->operation_id,
            'post_id' => (string) $row->post_id,
            'state' => (string) $row->state,
        ];
    }

    /**
     * @return array{operation_id:string,post_id:string,state:string,error_code:?string}|null
     */
    public function readStatus(string $operationId): ?array
    {
        $row = $this->database->connection()->selectOne(
            'SELECT operation_id, post_id, state, error_code FROM feed.read_publication_intent_v1(?::uuid)',
            [$operationId],
            false,
        );

        if ($row === null) {
            return null;
        }

        return [
            'operation_id' => (string) $row->operation_id,
            'post_id' => (string) $row->post_id,
            'state' => (string) $row->state,
            'error_code' => $row->error_code !== null ? (string) $row->error_code : null,
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    public function claimNext(int $leaseSeconds = 30): ?array
    {
        $row = $this->database->connection()->selectOne(
            <<<'SQL'
            SELECT id, account_id, company_id, origin_company_id, scope_kind, surface_kind,
                   surface_target_id, department_path::text AS department_path, actor_id,
                   idempotency_key, post_id, encode(input_digest, 'hex') AS input_digest_hex,
                   encode(payload_ciphertext, 'hex') AS payload_ciphertext_hex,
                   payload_key_version, operation_id, state, lease_token, fencing_token
            FROM feed.claim_publication_intent_v1(?)
            SQL,
            [$leaseSeconds],
            false,
        );

        return $row === null ? null : (array) $row;
    }

    public function complete(
        string $intentId,
        string $leaseToken,
        int $fencingToken,
        string $state,
        ?string $packagePostId,
        ?string $errorCode = null,
    ): bool {
        $row = $this->database->connection()->selectOne(
            'SELECT feed.complete_publication_intent_v1(?::uuid, ?::uuid, ?::bigint, ?::text, ?::uuid, ?::varchar) AS ok',
            [$intentId, $leaseToken, $fencingToken, $state, $packagePostId, $errorCode],
            false,
        );

        return (bool) ($row->ok ?? false);
    }
}
