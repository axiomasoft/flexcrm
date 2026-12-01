<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests;

use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionChanged;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Redis\RedisCollaborationControl;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\CollaborationTariffRestriction;
use Illuminate\Container\Container;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Http\Exceptions\HttpResponseException;
use PHPUnit\Framework\TestCase;

final class CollabAclGrantAndTariffKillTest extends TestCase
{
    public function testDisabledTariffDeniesCompanyRegardlessOfActor(): void
    {
        $tariffs = $this->createMock(TariffGatePort::class);
        $tariffs->expects($this->once())->method('hasFeature')->with(FilesTestScope::COMPANY, 'vaulter.collab')->willReturn(false);
        $container = new Container();
        $container->instance(TariffGatePort::class, $tariffs);

        try {
            new CollaborationTariffRestriction($container)->requireFeature(FilesTestScope::COMPANY);
            self::fail('The tariff gate must deny collaboration.');
        } catch (HttpResponseException $error) {
            self::assertSame(403, $error->getResponse()->getStatusCode());
            self::assertSame('tariff_feature_disabled', $error->getResponse()->getData(true)['code']);
        }
    }

    public function testRedisReceivesOnlyNamespacedWatermarkAndControlMetadata(): void
    {
        $connection = new class
        {
            public array $arguments = [];

            public function eval(string $script, int $numberOfKeys, string ...$arguments): int
            {
                $this->arguments = $arguments;

                return 1;
            }
        };
        $redis = $this->createMock(Factory::class);
        $redis->expects($this->once())->method('connection')->with('collab_control')->willReturn($connection);
        $scope = PermissionScope::forVector('subject', FilesTestScope::ACTOR, 'org_user');
        new RedisCollaborationControl($redis)->publish(new PermissionChanged(FilesTestScope::COMPANY, $scope, 2));

        self::assertSame([
            'vaulter:collab:pv:'.FilesTestScope::COMPANY,
            'subject:org_user:'.FilesTestScope::ACTOR,
            '2', '360', 'vaulter:collab:control',
            json_encode([
                'v' => 1, 'tenant_id' => FilesTestScope::COMPANY, 'scope' => 'drive', 'drive_id' => null,
                'type' => 'revoke_subject', 'subject_type' => 'org_user', 'subject_id' => FilesTestScope::ACTOR,
            ], JSON_THROW_ON_ERROR),
        ], $connection->arguments);
    }

    public function testGlobalFrameDoesNotInstallAnotherCompanysCounter(): void
    {
        $change = new PermissionChanged(FilesTestScope::COMPANY, PermissionScope::forVector('global'), 7);

        self::assertSame([
            'v' => 1, 'tenant_id' => FilesTestScope::COMPANY, 'scope' => 'global', 'drive_id' => null,
        ], $change->controlFrame());
    }
}
