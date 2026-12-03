<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure;

use Closure;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Connection;

final readonly class RestCommands
{
    public function __construct(private IdentityDatabase $database, private JcsCanonicalizer $jcs, private Encrypter $cipher) {}

    public function execute(string $identity, string $operation, string $key, array $inputs, Closure $command): array
    {
        $digest = hash('sha256', $this->jcs->canonicalize(json_encode((object) $inputs, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true));

        return $this->database->transaction(function (Connection $db) use ($identity, $operation, $key, $digest, $command): array {
            $admitted = $db->selectOne('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 6671)) AS allowed',
                [implode('|', [$identity, $operation, $key])], false);
            if ($admitted?->allowed !== true) {
                throw IdentityProblems::forCode('command_in_progress', 409);
            }
            $commands = $db->table('identity.cp_identities_rest_commands');
            $scope = ['identity_id' => $identity, 'operation' => $operation, 'idempotency_key' => $key];
            $existing = (clone $commands)->where($scope)->first();
            if ($existing !== null) {
                if (!hash_equals($existing->input_digest, $digest)) {
                    throw IdentityProblems::forCode('idempotency_payload_mismatch', 409);
                }
                $result = json_decode($this->cipher->decrypt($existing->result_ciphertext, false), true, flags: JSON_THROW_ON_ERROR);
                if (($result['replay_until'] ?? PHP_INT_MAX) <= now()->timestamp) {
                    throw IdentityProblems::forCode('idempotency_result_expired', 409);
                }
                unset($result['token'], $result['replay_until']);

                return [$result, true];
            }
            $result = $command();
            $commands->insert($scope + [
                'input_digest' => $digest, 'result_ciphertext' => $this->cipher->encrypt(json_encode(array_diff_key($result, ['token' => true]), JSON_THROW_ON_ERROR), false),
            ]);
            unset($result['replay_until']);

            return [$result, false];
        });
    }
}
