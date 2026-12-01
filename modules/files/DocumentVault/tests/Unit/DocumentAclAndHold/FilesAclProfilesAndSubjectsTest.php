<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use DocumentVault\Infrastructure\Vaulter\FlexCrmSubjectEnumerator;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesAclActor;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesAclBindings;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\RequireProjectedSubjects;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User;
use PHPUnit\Framework\TestCase;
use Vaulter\AzGuard\EnumeratingAzGuardPermissionDriver;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Drive\Profiles\Profile;
use Vaulter\Drive\Profiles\ProfileRegistry;

final class FilesAclProfilesAndSubjectsTest extends TestCase
{
    private const string DEPARTMENT = '0194f3a0-0005-7000-8000-000000000022';

    public function testConfiguredProfilesUseTheFrozenEnumeratingDriver(): void
    {
        $app = new Application;
        $config = new Repository;
        $app->instance('config', $config);
        FilesAclBindings::register($app);
        $profiles = $config->get('vaulter-drive.profiles');
        $registry = ProfileRegistry::fromConfig($profiles['providers'], $profiles['default'], $app);

        self::assertSame(['personal', 'company', 'department', 'crm-entity', 'vertical-object'], array_keys($registry->all()));
        foreach ($registry->all() as $profile) {
            self::assertSame('azguard_enumerating', $profile->getPermissionDriver());
        }
        self::assertSame(EnumeratingAzGuardPermissionDriver::class, $config->get('vaulter-drive.access.permission_drivers.azguard_enumerating'));

        $this->expectExceptionMessageMatches('/frozen/i');
        $registry->register((new Profile)->key('extra'));
    }

    public function testActorSubjectsContainExactlyOneActiveRole(): void
    {
        [$guard, $db, $enumerator] = $this->directory(FilesTestScope::COMPANY, [self::DEPARTMENT]);
        $actor = (new User)->setKeyType('string')->forceFill(['id' => FilesTestScope::ACTOR]);
        $subjects = $guard->within($db, FilesTestScope::forCompany(), static fn () => $enumerator->subjectsFor($actor));

        self::assertSame(['org_user', 'acc_role', 'org_company', 'org_department'], array_column($subjects, 'type'));
        self::assertSame([FilesTestScope::ACTOR, FilesTestScope::ROLE, FilesTestScope::COMPANY, self::DEPARTMENT], array_column($subjects, 'id'));
    }

    public function testTenantMismatchCannotFallBackToTheUpstreamModelSubject(): void
    {
        [$guard, $db, $enumerator] = $this->directory(FilesTestScope::OTHER_COMPANY, []);
        $actor = (new User)->setKeyType('string')->forceFill(['id' => FilesTestScope::ACTOR]);
        $guard->within($db, FilesTestScope::forCompany(), function () use ($enumerator, $actor): void {
            self::assertSame([], $enumerator->subjectsFor($actor));
            $this->expectException(AuthorizationException::class);
            (new RequireProjectedSubjects($enumerator))->subjectsFor($actor);
        });
    }

    private function directory(string $tenant, array $departments): array
    {
        $guard = new TenantSqlGuard;
        $db = $this->createMock(Connection::class);
        $db->method('transactionLevel')->willReturn(1);
        $manager = $this->createMock(DatabaseManager::class);
        $manager->method('connection')->with('pgsql')->willReturn($db);
        $manager->method('getConnections')->willReturn(['pgsql' => $db]);
        $resolver = $this->createMock(TenantResolver::class);
        $resolver->method('current')->willReturn($tenant);
        $directory = $this->createMock(SubjectDirectory::class);
        $directory->expects($tenant === FilesTestScope::COMPANY ? self::once() : self::never())
            ->method('departments')->with(FilesTestScope::COMPANY, FilesTestScope::ACTOR, FilesTestScope::ROLE)->willReturn($departments);

        return [$guard, $db, new FlexCrmSubjectEnumerator(new FilesAclActor($manager, $guard, $resolver), $directory)];
    }
}
