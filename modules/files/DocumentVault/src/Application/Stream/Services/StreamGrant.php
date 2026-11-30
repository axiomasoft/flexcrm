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
}
