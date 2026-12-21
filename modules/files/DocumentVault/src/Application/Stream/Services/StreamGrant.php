<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Stream\Services;

use FlexCrm\Modules\DocumentVault\Contracts\StreamGrantCodec;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;
use InvalidArgumentException;
use RuntimeException;

final readonly class StreamGrant
{
    public function __construct(private StreamGrantCodec $codec) {}

    public function issue(VaultScope $scope, string $node, string $revision, int $ttl, int $now): string
    {
        if ($ttl < 1 || $ttl > 300) {
            throw new InvalidArgumentException('Stream grant TTL must be between 1 and 300 seconds.');
        }
        $data = ['files-stream-v1', $scope->grantIdentity(), $node, $revision, $now + $ttl];

        return rtrim(strtr(base64_encode($this->codec->seal(json_encode($data, JSON_THROW_ON_ERROR))), '+/', '-_'), '=');
    }

    /** @return array{string,string} */
    public function verify(VaultScope $scope, string $grant, int $now): array
    {
        if (strlen($grant) > 4096 || preg_match('/\A[A-Za-z0-9_-]+\z/', $grant) !== 1) {
            throw new RuntimeException('Invalid stream grant.');
        }
        $encrypted = base64_decode(strtr($grant, '-_', '+/'), true);
        if ($encrypted === false) {
            throw new RuntimeException('Invalid stream grant.');
        }
        $data = json_decode($this->codec->open($encrypted), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data) || count($data) !== 5 || $data[0] !== 'files-stream-v1' || $data[1] !== $scope->grantIdentity()
            || !is_string($data[2]) || !is_string($data[3]) || !is_int($data[4]) || $data[4] <= $now || $data[4] - $now > 300) {
            throw new RuntimeException('Invalid or expired stream grant.');
        }

        return [$data[2], $data[3]];
    }

    public function issueSigning(
        VaultScope $scope,
        string $node,
        string $revision,
        string $revisionKind,
        string $sourceDigest,
        ?string $envelopeRef,
        int $ttl,
        int $now,
    ): string {
        if ($ttl < 1 || $ttl > 300) {
            throw new InvalidArgumentException('Stream grant TTL must be between 1 and 300 seconds.');
        }
        if (!in_array($revisionKind, ['file', 'document'], true)
            || preg_match('/\A[0-9a-f]{64}\z/', $sourceDigest) !== 1
            || ($envelopeRef !== null && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $envelopeRef) !== 1)) {
            throw new InvalidArgumentException('Invalid signing stream grant binding.');
        }
        $data = ['files-signing-stream-v1', $scope->grantIdentity(), $node, $revision, $revisionKind, $sourceDigest, $envelopeRef, $now + $ttl];

        return rtrim(strtr(base64_encode($this->codec->seal(json_encode($data, JSON_THROW_ON_ERROR))), '+/', '-_'), '=');
    }

    /**
     * @return array{purpose: 'file'|'signing', node: string, revision: string, revisionKind?: 'file'|'document', sourceDigest?: string, envelopeRef?: ?string}
     */
    public function inspect(VaultScope $scope, string $grant, int $now): array
    {
        if (strlen($grant) > 4096 || preg_match('/\A[A-Za-z0-9_-]+\z/', $grant) !== 1) {
            throw new RuntimeException('Invalid stream grant.');
        }
        $encrypted = base64_decode(strtr($grant, '-_', '+/'), true);
        if ($encrypted === false) {
            throw new RuntimeException('Invalid stream grant.');
        }
        $data = json_decode($this->codec->open($encrypted), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException('Invalid stream grant.');
        }
        if (($data[0] ?? null) === 'files-stream-v1' && count($data) === 5) {
            if ($data[1] !== $scope->grantIdentity()
                || !is_string($data[2]) || !is_string($data[3]) || !is_int($data[4])
                || $data[4] <= $now || $data[4] - $now > 300) {
                throw new RuntimeException('Invalid or expired stream grant.');
            }

            return ['purpose' => 'file', 'node' => $data[2], 'revision' => $data[3]];
        }
        if (($data[0] ?? null) === 'files-signing-stream-v1' && count($data) === 8) {
            if ($data[1] !== $scope->grantIdentity()
                || !is_string($data[2]) || !is_string($data[3])
                || !in_array($data[4], ['file', 'document'], true)
                || !is_string($data[5]) || preg_match('/\A[0-9a-f]{64}\z/', $data[5]) !== 1
                || ($data[6] !== null && (!is_string($data[6]) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $data[6]) !== 1))
                || !is_int($data[7]) || $data[7] <= $now || $data[7] - $now > 300) {
                throw new RuntimeException('Invalid or expired signing stream grant.');
            }

            return [
                'purpose' => 'signing',
                'node' => $data[2],
                'revision' => $data[3],
                'revisionKind' => $data[4],
                'sourceDigest' => $data[5],
                'envelopeRef' => $data[6],
            ];
        }

        throw new RuntimeException('Invalid or expired stream grant.');
    }
}
