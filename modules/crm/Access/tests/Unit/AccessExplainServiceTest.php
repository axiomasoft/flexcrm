<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use Flex\Kernel\Entitlements\TariffGatePort;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use Flex\Wire\WireError;
use FlexCrm\Modules\Access\Application\AccessExplainService;
use FlexCrm\Modules\Access\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Access\Application\Ports\RoleRepository;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccessExplainServiceTest extends TestCase
{
    /** @return iterable<string, array{DomainProblem|WireError, string}> */
    public static function denials(): iterable
    {
        yield 'domain RBAC' => [AccessControlProblems::fromCode('authorization_denied'), 'rbac_denied'];
        yield 'wire RBAC' => [new WireError('authorization_denied', 403, 'Denied'), 'rbac_denied'];
        yield 'role' => [AccessControlProblems::fromCode('role_inactive'), 'active_role_mismatch'];
        yield 'field' => [AccessControlProblems::fromCode('invalid_query_field', 400), 'fls_denied'];
        yield 'tariff' => [new DomainProblem(ProblemCategory::EntitlementRequired, 'entitlements.tariff_feature_disabled', 'Disabled'), 'tariff_feature_disabled'];
    }

    #[DataProvider('denials')]
    public function testDenialKeepsItsAccessStage(DomainProblem|WireError $error, string $reason): void
    {
        $service = $this->service($error);
        $result = $service->explain('account', 1, 'crm.deal.view', null);
        self::assertFalse($result['allowed']);
        self::assertSame($reason, $result['deny_reason']);

        if (in_array($reason, ['rbac_denied', 'tariff_feature_disabled'], true)) {
            $effective = $service->effective(['crm.deal.view'], 'company', 'role', 1, 1);
            self::assertSame([], (array) $effective['permissions']);
        }
    }

    public function testOtherDomainsWithTheSameReasonCannotSilentlyRemoveCapabilities(): void
    {
        $error = new DomainProblem(ProblemCategory::Unavailable, 'directory.authorization_denied', 'Offline');
        $this->expectExceptionObject($error);
        $this->service($error)->effective(['crm.deal.view'], 'company', 'role', 1, 1);
    }

    private function service(DomainProblem|WireError $error): AccessExplainService
    {
        $pipeline = $this->createStub(AccessPipeline::class);
        $pipeline->method('prepare')->willThrowException($error);

        return new AccessExplainService(
            $pipeline,
            $this->createStub(RoleRepository::class),
            $this->createStub(AuditLogRepository::class),
            $this->createStub(FieldPolicyEnforcer::class),
            $this->createStub(TariffGatePort::class),
        );
    }
}
