<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentTemplates;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\SealRenderedRevisionAction;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\SealRenderedRevisionInput;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\PgRenderJobs;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Repositories\SealRenderedRevisionRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\TestCase;
use Vaulter\Drive\Access\OperationGuard;

final class SealRenderedRevisionTest extends TestCase
{
    public function test_input_validates_uuid_digest_version_and_retention_class(): void
    {
        $job = '00000000-0000-7000-8000-000000000001';
        $digest = '1abf0a9d14366178df9d1837ce412e8ab8f63f3900ae9b665a8ebf7d51e562a3';

        $valid = new SealRenderedRevisionInput($job, 3, $digest, 'contract');
        self::assertSame($job, $valid->job);
        self::assertSame(3, $valid->renderVersion);
        self::assertSame($digest, $valid->digest);
        self::assertSame('fz402_art29', $valid->basisCode());
        self::assertSame(5, $valid->retentionYears());
        self::assertSame('2032-01-01T00:00:00Z', $valid->holdUntil(2026));

        $allowedBasis = ['fz402_art29', 'nk_art23', 'hr_archive', 'litigation', 'audit'];
        foreach (array_keys(SealRenderedRevisionInput::RETENTION_BASIS_MAP) as $class) {
            $parsed = new SealRenderedRevisionInput($job, 1, $digest, $class);
            self::assertContains($parsed->basisCode(), $allowedBasis);
            self::assertGreaterThanOrEqual(5, $parsed->retentionYears());
            self::assertNotEmpty($parsed->holdUntil(2026));
        }

        $personnel = new SealRenderedRevisionInput($job, 1, $digest, 'personnel');
        self::assertSame('hr_archive', $personnel->basisCode());
        self::assertSame(50, $personnel->retentionYears());

        foreach ([
            ['not-a-uuid', 1, $digest, 'contract'],
            [$job, 0, $digest, 'contract'],
            [$job, 1, strtoupper($digest), 'contract'],
            [$job, 1, 'short', 'contract'],
            [$job, 1, $digest, 'unknown_class'],
        ] as [$badJob, $badVer, $badDigest, $badClass]) {
            try {
                new SealRenderedRevisionInput($badJob, $badVer, $badDigest, $badClass);
                self::fail('Expected invalid seal input to throw DomainProblem.');
            } catch (DomainProblem $problem) {
                self::assertSame(422, $problem->httpStatus());
            }
        }
    }

    public function test_action_requires_idempotency_key_before_repository_call(): void
    {
        $db = $this->createStub(DatabaseManager::class);
        $tx = (new \ReflectionClass(OfficeFilesTransactionContext::class))->newInstanceWithoutConstructor();
        $access = (new \ReflectionClass(OperationGuard::class))->newInstanceWithoutConstructor();
        $jobs = new PgRenderJobs($db, $tx, new \FlexChassis\Wire\Jcs\JcsCanonicalizer());
        $repo = new SealRenderedRevisionRepository($db, $tx, $jobs, new JcsCanonicalizer(), $access);
        $entitlements = $this->createMock(RenderEntitlements::class);
        $entitlements->expects(self::once())->method('storageLimit')->willReturn(null);
        $actor = new class implements Authenticatable, Authorizable {
            public function can($abilities, $arguments = []): bool { return $abilities === 'files.template.seal'; }
            public function getAuthIdentifierName(): string { return 'id'; }
            public function getAuthIdentifier(): string { return '00000000-0000-7000-8000-000000000030'; }
            public function getAuthPasswordName(): string { return ''; }
            public function getAuthPassword(): string { return ''; }
            public function getRememberTokenName(): string { return ''; }
            public function getRememberToken(): ?string { return null; }
            public function setRememberToken($value): void {}
        };
        $guard = $this->createStub(Guard::class);
        $guard->method('user')->willReturn($actor);
        $auth = $this->createStub(AuthFactory::class);
        $auth->method('guard')->willReturn($guard);
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: '00000000-0000-7000-8000-000000000010',
            incarnation: 'active',
            scopeId: '00000000-0000-7000-8000-000000000020',
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: ['00000000-0000-7000-8000-000000000020'],
            actorId: '00000000-0000-7000-8000-000000000030',
            activeRoleId: '00000000-0000-7000-8000-000000000040',
            searchPath: SchemaSearchPath::from(['files', 'ext']),
            scopeGucNoun: 'company',
        );
        $action = new SealRenderedRevisionAction($repo, $entitlements, $auth, $scope);
        $input = new SealRenderedRevisionInput(
            '00000000-0000-7000-8000-000000000001',
            3,
            '1abf0a9d14366178df9d1837ce412e8ab8f63f3900ae9b665a8ebf7d51e562a3',
            'contract',
        );
        $ctx = new OperationContext(
            accountId: UuidV7::fromString('00000000-0000-7000-8000-000000000010'),
            activeCompanyId: UuidV7::fromString('00000000-0000-7000-8000-000000000020'),
            companyMode: 'company',
            visibleCompanyIds: ['00000000-0000-7000-8000-000000000020'],
            actorUserId: UuidV7::fromString('00000000-0000-7000-8000-000000000030'),
            activeRoleId: UuidV7::fromString('00000000-0000-7000-8000-000000000040'),
            orgScopeLtree: null,
            licensedAppSlots: [],
            policyEpoch: 1,
            operationId: UuidV7::fromString('00000000-0000-7000-8000-000000000001'),
            idempotencyKey: null,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );

        $this->expectException(DomainProblem::class);
        try {
            $_ = $action->execute($input, $ctx);
        } catch (DomainProblem $problem) {
            self::assertSame(400, $problem->httpStatus());
            throw $problem;
        }
    }

    public function test_action_denies_caller_without_seal_permission(): void
    {
        $db = $this->createStub(DatabaseManager::class);
        $tx = (new \ReflectionClass(OfficeFilesTransactionContext::class))->newInstanceWithoutConstructor();
        $access = (new \ReflectionClass(OperationGuard::class))->newInstanceWithoutConstructor();
        $jobs = new PgRenderJobs($db, $tx, new \FlexChassis\Wire\Jcs\JcsCanonicalizer());
        $repo = new SealRenderedRevisionRepository($db, $tx, $jobs, new JcsCanonicalizer(), $access);
        $entitlements = $this->createMock(RenderEntitlements::class);
        $entitlements->expects(self::never())->method('storageLimit');
        $actor = new class implements Authenticatable, Authorizable {
            public function can($abilities, $arguments = []): bool { return false; }
            public function getAuthIdentifierName(): string { return 'id'; }
            public function getAuthIdentifier(): string { return '00000000-0000-7000-8000-000000000030'; }
            public function getAuthPasswordName(): string { return ''; }
            public function getAuthPassword(): string { return ''; }
            public function getRememberTokenName(): string { return ''; }
            public function getRememberToken(): ?string { return null; }
            public function setRememberToken($value): void {}
        };
        $guard = $this->createStub(Guard::class);
        $guard->method('user')->willReturn($actor);
        $auth = $this->createStub(AuthFactory::class);
        $auth->method('guard')->willReturn($guard);
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: '00000000-0000-7000-8000-000000000010',
            incarnation: 'active',
            scopeId: '00000000-0000-7000-8000-000000000020',
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: ['00000000-0000-7000-8000-000000000020'],
            actorId: '00000000-0000-7000-8000-000000000030',
            activeRoleId: '00000000-0000-7000-8000-000000000040',
            searchPath: SchemaSearchPath::from(['files', 'ext']),
            scopeGucNoun: 'company',
        );
        $action = new SealRenderedRevisionAction($repo, $entitlements, $auth, $scope);
        $input = new SealRenderedRevisionInput(
            '00000000-0000-7000-8000-000000000001',
            3,
            '1abf0a9d14366178df9d1837ce412e8ab8f63f3900ae9b665a8ebf7d51e562a3',
            'contract',
        );
        $ctx = new OperationContext(
            accountId: UuidV7::fromString('00000000-0000-7000-8000-000000000010'),
            activeCompanyId: UuidV7::fromString('00000000-0000-7000-8000-000000000020'),
            companyMode: 'company',
            visibleCompanyIds: ['00000000-0000-7000-8000-000000000020'],
            actorUserId: UuidV7::fromString('00000000-0000-7000-8000-000000000030'),
            activeRoleId: UuidV7::fromString('00000000-0000-7000-8000-000000000040'),
            orgScopeLtree: null,
            licensedAppSlots: [],
            policyEpoch: 1,
            operationId: UuidV7::fromString('00000000-0000-7000-8000-000000000001'),
            idempotencyKey: 'idem-1',
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );

        $this->expectException(DomainProblem::class);
        try {
            $_ = $action->execute($input, $ctx);
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            throw $problem;
        }
    }
}
