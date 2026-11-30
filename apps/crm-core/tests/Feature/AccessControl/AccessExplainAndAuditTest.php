<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\AccessControl\Application\AccessBatchEvaluator;
use FlexCrm\Modules\AccessControl\Application\AccessExplainService;
use FlexCrm\Modules\AccessControl\Application\RoleAdministrationService;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Modules\AccessControl\Application\Tx1EpochFenceRevalidator;
use FlexCrm\Modules\AccessControl\Application\ActiveRoleSwitchService;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessInput;
use FlexCrm\Modules\AccessControl\Presentation\Wire\AccessInternalWireController;
use FlexCrm\Modules\OrgStructure\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';

final class AccessExplainAndAuditTest extends TestCase
{
    public static function failures(): iterable
    {
        yield ['Tariff', 'tariff_feature_disabled', 'ai.agent.view', false, null, []];
        yield ['ActiveRole', 'active_role_mismatch', 'org.member.view', false, null, []];
        yield ['RBAC', 'rbac_denied', 'org.member.view', true, null, []];
        yield ['FLS', 'fls_denied', 'org.member.view', true, 'employee.salary', [
            'effect' => 'allow', 'data_scope' => 'company', 'condition' => [], 'stage_scope' => [],
            'field_policy' => ['default_mode' => 'read_only', 'fields' => ['employee.salary' => ['mode' => 'hidden']]],
        ]];
    }

    #[DataProvider('failures')]
    public function test_trace_marks_only_the_first_denial(string $stage, string $reason, string $capability, bool $active, ?string $field, array $grant): void
    {
        $actual = AccessBatchEvaluator::denyReason((object) [], $active, ['capability' => $capability, 'field' => $field], $grant ?: null);
        self::assertSame($reason, $actual);
        $output = AccessExplainService::trace($actual);
        self::assertFalse($output['allowed']);
        self::assertSame(AccessExplainService::STAGES, array_column($output['trace'], 'stage'));
        $failed = array_search($stage, AccessExplainService::STAGES, true);
        foreach ($output['trace'] as $index => $entry) {
            self::assertSame($index < $failed ? 'passed' : ($index === $failed ? 'denied' : 'skipped'), $entry['status']);
            self::assertSame($index === $failed ? $reason : null, $entry['deny_reason']);
        }
    }

    public function test_audit_uses_strict_keyset_and_drops_private_payload_fields(): void
    {
        $db = $this->createMock(ConnectionInterface::class);
        $builder = $this->createMock(Builder::class);
        $db->expects($this->once())->method('table')->with('access.azg_audit_log')->willReturn($builder);
        $where = [];
        $builder->method('where')->willReturnCallback(static function (...$args) use ($builder, &$where): Builder {
            $where[] = $args;

            return $builder;
        });
        $builder->expects($this->once())->method('whereRaw')->with("payload->>'company_id' = ?", ['company'])->willReturnSelf();
        $builder->method('when')->willReturnCallback(static fn (bool $enabled, callable $then): Builder => $enabled ? $then($builder) : $builder);
        $builder->expects($this->once())->method('orderByDesc')->with('id')->willReturnSelf();
        $builder->expects($this->once())->method('limit')->with(2)->willReturnSelf();
        $row = static fn (int $id): object => (object) ['id' => $id, 'type' => 'role.switched', 'subject_type' => 'user',
            'subject_id' => 'user', 'actor_id' => 'user', 'occurred_at' => '2026-11-30 20:00:00', 'payload' => 'secret command receipt'];
        $builder->method('get')->willReturn(new Collection([$row(41), $row(40)]));

        $pipeline = $this->createMock(AccessPipelinePort::class);
        $fields = $this->createMock(FieldPolicyEnforcerPort::class);
        $fields->method('projectRead')->willReturnCallback(static fn (ResolvedFieldPolicy $policy, array $record): array => $record);
        $policy = ResolvedFieldPolicy::resolve(['id'], ['default_mode' => 'read_only']);
        $auth = new PreparedAuthorization($db, 'account', 'company', 'user', 'user', 'user', 'role', 'code', 'session', 'assignment',
            1, 1, 1, 1, 1, 1, 'audit.log.view', $policy);
        $pipeline->expects($this->once())->method('prepare')->with('audit.log.view')->willReturn($auth);
        $pipeline->expects($this->once())->method('execute')->willReturnCallback(static fn (PreparedAuthorization $prepared, callable $run): mixed => $run($db));
        $roles = new RoleAdministrationService($pipeline, $this->newWithoutConstructor(FlexCrmAccessContext::class),
            new Tx1EpochFenceRevalidator(), $this->newWithoutConstructor(\AzGuard\AzGuard::class),
            $this->newWithoutConstructor(\AzGuard\Authorization\Internal\Authorizer::class));
        $page = (new AccessExplainService($pipeline, $roles, $fields, $this->createMock(TariffGatePort::class)))->audit(1, '42');

        self::assertContains(['id', '<', '42'], array_map(static fn (array $clause): array => array_slice($clause, 0, 3), $where));
        self::assertSame('41', $page['next_cursor']);
        self::assertSame(['41'], array_column($page['data'], 'id'));
        self::assertArrayNotHasKey('payload', $page['data'][0]);
    }

    public function test_duplicate_batch_references_are_invalid(): void
    {
        $check = (object) ['ref_id' => '2', 'capability' => 'org.company.view',
            'resource_type' => 'org_company', 'resource_id' => WireFixture::COMPANY];
        self::assertSame($check->resource_id, AccessInput::batch(['checks' => [$check]])[2]['resource_id']);

        $this->expectException(\FlexChassis\Wire\WireError::class);
        AccessInput::batch(['checks' => [$check, clone $check]]);
    }

    public function test_invalid_wire_signature_stops_before_cache_or_tenant_access(): void
    {
        $fixture = new WireFixture();
        $headers = new WireHeaderConfig('FlexCrm', 'crm-core', signatureSuffix: 'Context-Sig');
        $wire = new WireProtocol($headers, $fixture, static fn (): int => WireFixture::NOW);
        $transport = $this->createMock(WireTransportInterface::class);
        $transport->expects($this->never())->method('send');
        $cache = $this->createMock(CacheFactory::class);
        $cache->expects($this->never())->method('store');
        $client = new ControlPlaneIdentityWireClient(new WireClient($wire, $transport, static fn (): array => []), $headers);
        $controller = new AccessInternalWireController($wire, $client, $this->newWithoutConstructor(AccessBatchEvaluator::class), $cache);
        $operation = new WireOperation('crm-core.access.evaluate', 'POST', '/internal/v1/access/evaluate', mutation: false);
        $signed = $fixture->request(operation: $operation);
        $request = Request::create($signed->path, $signed->method, content: $signed->body);
        $request->headers->add($signed->headers);
        $request->headers->set('FlexCrm-Signature', 'v1;kid=active;sig='.str_repeat('0', 64));
        $response = $controller($request);
        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('invalid_signature', (string) $response->getContent());
    }

    public function test_initial_selection_never_replaces_an_invalidated_binding(): void
    {
        $default = (object) ['assignment_id' => 'default-assignment', 'id' => 'default-role', 'is_default' => true];
        $other = (object) ['assignment_id' => 'other-assignment', 'id' => 'other-role', 'is_default' => false];
        self::assertSame('default-role', ActiveRoleSwitchService::selection(null, [$default, $other])['initial_role']);
        self::assertSame('other-role', ActiveRoleSwitchService::selection(null, [$other])['initial_role']);
        self::assertSame(['role_inactive' => true, 'initial_role' => null], ActiveRoleSwitchService::selection(
            (object) ['invalidated_at' => 'now', 'unexpired' => true, 'assignment_id' => 'other-assignment'], [$default, $other],
        ));
    }

    private function newWithoutConstructor(string $class): object
    {
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }
}
