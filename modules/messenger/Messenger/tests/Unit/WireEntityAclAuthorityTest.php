<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\Testing\ContractDouble;
use FlexChassis\Wire\Testing\DoubleServer;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Access\WireEntityAclAuthority;
use FlexCrm\Modules\Messenger\Infrastructure\Media\MessengerWireClient;
use FlexCrm\Modules\Messenger\Infrastructure\Wire\EntityDiscussionNonceStore;
use FlexCrm\Modules\Messenger\Infrastructure\Wire\MessengerWire;
use FlexCrm\Modules\Messenger\Infrastructure\Wire\WireEntityAuthorityClient;
use FlexCrm\Modules\Messenger\Tests\Support\AccessFixture as Fixture;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/Support/AccessFixture.php';

final class WireEntityAclAuthorityTest extends TestCase
{
    #[DataProvider('provisionableTypes')]
    public function testEvaluateUsesContractReplyInTheActiveCompany(string $type, string $resourceType, string $capability): void
    {
        $entity = new EntityReference($type, Fixture::MESSAGE);
        $authority = $this->authority('evaluate', static function (WireCall $call) use ($entity, $resourceType, $capability): WireResult {
            self::assertCompanyScope($call);
            $check = $call->payload();
            self::assertSame($resourceType, $check->resource_type);
            self::assertSame($capability, $check->capability);
            self::assertSame($entity->id, $check->resource_id);

            return self::allowed();
        });

        $decision = $authority->evaluate(self::holdingAccess(), $entity, provisioning: true);

        self::assertTrue($decision->allowed);
        self::assertFalse($decision->archived);
        self::assertSame([Fixture::ACTOR => 'participant'], $decision->subscribers);
    }

    public static function provisionableTypes(): iterable
    {
        yield 'deal' => ['deal', 'crm_deal', 'crm.deal.view'];
        yield 'task' => ['task', 'tsk_task', 'tsk.task.view'];
    }

    public function testAllowWithoutLifecycleProofCanAuthorizeReadsButCannotProvision(): void
    {
        $entity = new EntityReference('company', Fixture::COMPANY_A);
        $authority = $this->authority('evaluate', static fn (): WireResult => self::allowed());

        self::assertTrue($authority->evaluate(self::holdingAccess(), $entity, provisioning: false)->allowed);

        $this->expectException(DomainProblem::class);
        $this->expectExceptionMessage('Entity ACL authority is unavailable.');
        $authority->evaluate(self::holdingAccess(), $entity, provisioning: true);
    }

    public function testHoldingBatchKeepsTheScopedAuthorityAllowAndDenyDecisions(): void
    {
        $company = new EntityReference('company', Fixture::COMPANY_A);
        $otherCompany = new EntityReference('company', Fixture::COMPANY_B);
        $authority = $this->authority('check_batch', static function (WireCall $call) use ($company, $otherCompany): WireResult {
            self::assertCompanyScope($call);
            self::assertSame([$company->key(), $otherCompany->key()], array_column($call->payload()->checks, 'ref_id'));

            return WireResult::applied((object) [
                'results' => (object) [
                    $company->key() => (object) ['allowed' => true, 'deny_reason' => null],
                    $otherCompany->key() => (object) ['allowed' => false, 'deny_reason' => 'rls_denied'],
                ],
                'access_epoch' => 1, 'evaluated_at' => '2026-06-02T00:00:00Z',
            ]);
        });

        self::assertSame([$company->key() => true, $otherCompany->key() => false],
            $authority->checkBatch(self::holdingAccess(), [$company, $otherCompany]));
    }

    public function testFromEnvironmentUsesMessengerWireHeaders(): void
    {
        $database = $this->createStub(DatabaseManager::class);
        $headers = MessengerWire::headers();
        foreach ([WireEntityAclAuthority::fromEnvironment($database), WireEntityAuthorityClient::fromEnvironment($database)] as $client) {
            $protocol = (new \ReflectionProperty($client, 'protocol'))->getValue($client);
            self::assertEquals($headers, $protocol->headers);
        }
        $media = MessengerWireClient::fromEnvironment($database);
        self::assertEquals($headers, (new \ReflectionProperty($media, 'headers'))->getValue($media));
    }

    public function testSignedDiscussionReadClaimsTheNonceOnceAcrossRequests(): void
    {
        $cache = $this->createMock(Factory::class);
        $cache->expects(self::exactly(2))->method('store')->with('central')->willReturn(new Repository(new ArrayStore()));
        [$messenger, $crm] = $this->protocols(new EntityDiscussionNonceStore($cache));
        $operation = new WireOperation('messenger.channels.entities_exists_batch', 'POST', '/internal/v1/comms/entities/exists-batch', mutation: false);
        $context = WireContext::fromClaims([
            ...self::holdingAccess()->wireClaims, 'issuer_cell' => 'crm', 'audience_cell' => 'messenger',
        ], $crm->headers);
        $request = $crm->request($operation, $context, Fixture::MESSAGE, null, '{"entities":[]}', 500,
            '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01');

        self::assertSame(Fixture::COMPANY_A, $messenger->verifyRequest($request, $operation)->context->scopeId);
        $this->expectException(WireError::class);
        $this->expectExceptionCode(409);
        $messenger->verifyRequest($request, $operation);
    }

    private static function assertCompanyScope(WireCall $call): void
    {
        self::assertSame(ScopeMode::Scoped, $call->context->scopeMode);
        self::assertSame(Fixture::COMPANY_A, $call->context->scopeId);
        self::assertSame(Fixture::ACTOR, $call->context->actorId);
        self::assertSame(Fixture::ROLE, $call->context->activeRoleId);
    }

    private static function allowed(): WireResult
    {
        return WireResult::applied((object) [
            'allowed' => true, 'deny_reason' => null, 'effective_scope' => 'company', 'fls_policy_hash' => str_repeat('0', 64),
            'access_epoch' => 1, 'role_revision' => 1, 'policy_epoch' => 1,
        ]);
    }

    /** @return array{WireProtocol, WireProtocol} */
    private function protocols(?EntityDiscussionNonceStore $nonces = null): array
    {
        $keys = $this->createStub(KeyRingInterface::class);
        $keys->method('signingKey')->willReturn(new WireKey('active', str_repeat('k', 32)));
        $keys->method('verificationKey')->willReturn(new WireKey('active', str_repeat('k', 32)));
        $cells = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];
        $headers = new WireHeaderConfig('FlexCrm', 'crm', $cells, 'central',
            signatureSuffix: 'Context-Sig', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode');

        return [
            new WireProtocol(MessengerWire::headers(), $keys, nonceStore: $nonces),
            new WireProtocol($headers, $keys, nonceStore: new InMemoryRingNonceStore()),
        ];
    }

    /** @param Closure(WireCall): WireResult $handler */
    private function authority(string $operation, Closure $handler): WireEntityAclAuthority
    {
        [$comms, $crm] = $this->protocols();
        $rpc = new WireOperation('crm.access.'.$operation, 'POST', '/internal/v1/access/'.$operation, mutation: false);
        $database = $this->createStub(DatabaseManager::class);
        $database->method('getConnections')->willReturn([]);

        return new WireEntityAclAuthority($database, $comms, new ContractDouble(new DoubleServer($crm, $rpc, $handler)));
    }

    private static function holdingAccess(): MessengerAccess
    {
        $access = Fixture::access(holding: true);

        return new MessengerAccess($access->scope, $access->crossCompanyDirectEnabled, $access->capabilities, [
            'account_id' => Fixture::ACCOUNT, 'incarnation' => $access->scope->incarnation,
            'actor_id' => Fixture::ACTOR, 'company_id' => Fixture::COMPANY_A, 'company_mode' => $access->scope->scopeMode->value,
            'active_role_id' => Fixture::ROLE, 'active_role_slug' => 'sales_manager', 'role_revision' => 1,
            'policy_epoch' => 1, 'access_epoch' => 1, 'org_epoch' => 1, 'issuer_cell' => 'messenger', 'audience_cell' => 'crm',
            'issued_at_unix_ms' => 0, 'nonce' => '0000000000000000', 'hop_count' => 0,
        ]);
    }
}
