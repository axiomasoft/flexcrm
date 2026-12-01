<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Repositories;

use FlexCrm\Modules\AgentRuntime\Application\Ports\PiiMap;
use FlexCrm\Modules\AgentRuntime\Contracts\RunContext;
use FlexCrm\Modules\AgentRuntime\Domain\SealedPayload;
use Illuminate\Database\PostgresConnection;

final readonly class PostgresPiiMapRepository implements PiiMap
{
    public function __construct(private TenantAgentDatabase $db) {}

    public function save(RunContext $run, string $category, string $slot, string $placeholder, string $blind, string $subject, SealedPayload $payload): ?string
    {
        return $this->db->run($run->initiator, static function (PostgresConnection $db) use ($run, $category, $slot, $placeholder, $blind, $subject, $payload): ?string {
            $scope = [$run->initiator->company(), $run->sessionId];
            $db->affectingStatement(<<<'SQL'
                INSERT INTO ai.ai_pii_map (
                    company_id, scope_type, scope_id, category, slot_code, placeholder_key, session_blind_hmac,
                    subject_erasure_hmac, ciphertext, gcm_nonce, gcm_tag, kms_key_version, expires_at)
                VALUES (?, 'session', ?, ?, ?, ?, decode(?, 'hex'), decode(?, 'hex'), decode(?, 'hex'),
                    decode(?, 'hex'), decode(?, 'hex'), ?, now() + interval '30 days')
                ON CONFLICT DO NOTHING
                SQL, [...$scope, $category, $slot, $placeholder, $blind, $subject, bin2hex($payload->ciphertext),
                    bin2hex($payload->nonce), bin2hex($payload->tag), $payload->version]);
            $row = $db->selectOne(<<<'SQL'
                SELECT placeholder_key FROM ai.ai_pii_map
                WHERE company_id = ? AND scope_type = 'session' AND scope_id = ? AND category = ?
                    AND session_blind_hmac = decode(?, 'hex') AND expires_at > clock_timestamp()
                SQL, [...$scope, $category, $blind], false);

            return $row?->placeholder_key;
        });
    }

    public function find(RunContext $run, string $placeholder): ?SealedPayload
    {
        return $this->db->run($run->initiator, static function (PostgresConnection $db) use ($run, $placeholder): ?SealedPayload {
            $row = $db->selectOne(<<<'SQL'
                SELECT encode(ciphertext, 'hex') AS ciphertext, encode(gcm_nonce, 'hex') AS nonce, encode(gcm_tag, 'hex') AS tag, kms_key_version
                FROM ai.ai_pii_map WHERE company_id = ? AND scope_type = 'session' AND scope_id = ?
                    AND placeholder_key = ? AND expires_at > clock_timestamp()
                SQL, [$run->initiator->company(), $run->sessionId, $placeholder], false);

            return $row === null ? null : new SealedPayload((string) hex2bin($row->ciphertext), (string) hex2bin($row->nonce),
                (string) hex2bin($row->tag), (int) $row->kms_key_version);
        });
    }

    public function exists(RunContext $run): bool
    {
        return $this->db->run($run->initiator, static fn (PostgresConnection $db): bool => $db->scalar(<<<'SQL'
            SELECT EXISTS (SELECT 1 FROM ai.ai_pii_map WHERE company_id = ? AND scope_type = 'session' AND scope_id = ?
                AND expires_at > clock_timestamp())
            SQL, [$run->initiator->company(), $run->sessionId], false) === true);
    }
}
