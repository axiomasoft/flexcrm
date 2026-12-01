<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests;

use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\CollaborationSecretsInvariant;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Vaulter\Collaboration\Configuration\CollaborationOptions;

final class CollabStrictProfileUuidAndSecretsInvariantTest extends TestCase
{
    private const string JWT = '0123456789abcdef0123456789abcdef';
    private const string WEBHOOK = 'abcdef0123456789abcdef0123456789';

    public function testUuidHostKeepsStrictDurableProfile(): void
    {
        $previous = getenv('VAULTER_HOST_KEYS');
        putenv('VAULTER_HOST_KEYS=uuid');
        try {
            $config = $this->configuration();
            $options = CollaborationOptions::fromArray($config);
            CollaborationSecretsInvariant::assertValid($options);
            self::assertTrue($options->strictProfile());
            self::assertSame('durable', $options->mode());
            self::assertSame('redis', $options->drainCacheStore());
            self::assertSame(300, $options->hubTokenTtl());
        } finally {
            putenv($previous === false ? 'VAULTER_HOST_KEYS' : 'VAULTER_HOST_KEYS='.$previous);
        }
    }

    #[DataProvider('invalidSecrets')]
    public function testBootRejectsInvalidSecrets(array $keys, string $webhook): void
    {
        $config = $this->configuration();
        $config['hub']['jwt_keys'] = $keys;
        $config['hub']['webhook_secret'] = $webhook;

        $this->expectException(RuntimeException::class);
        CollaborationSecretsInvariant::assertValid(CollaborationOptions::fromArray($config));
    }

    public static function invalidSecrets(): array
    {
        return [
            'equal active secret' => [['active' => self::JWT], self::JWT],
            'equal retained secret' => [['active' => self::JWT, 'old' => self::WEBHOOK], self::WEBHOOK],
            'short webhook' => [['active' => self::JWT], 'short'],
            'short JWT key' => [['active' => 'short'], self::WEBHOOK],
            'unknown active kid' => [['previous' => self::JWT], self::WEBHOOK],
        ];
    }

    private function configuration(): array
    {
        $config = require dirname(__DIR__, 5).'/apps/files/config/vaulter-collaboration.php';
        $config['hub']['jwt_keys'] = ['active' => self::JWT];
        $config['hub']['jwt_active_kid'] = 'active';
        $config['hub']['webhook_secret'] = self::WEBHOOK;

        return $config;
    }
}
