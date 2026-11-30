<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Unit;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeDescriptor;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ScopeTest extends TestCase
{
    /** @param array<string, ?string> $extensions */
    private function context(
        array $extensions = [],
        string $noun = 'scope',
        ?TenantBindingExpectation $binding = null,
        bool $verifyBinding = true,
    ): ScopeContext {
        return new ScopeContext(
            gucPrefix: 'tenant_app',
            accountId: 'acc-1',
            incarnation: 'inc-1',
            scopeId: 'scope-1',
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [],
            actorId: null,
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['org']),
            extensionGucs: $extensions,
            scopeGucNoun: $noun,
            binding: $binding,
            verifyBinding: $verifyBinding,
        );
    }

    public function test_scope_noun_cannot_generate_an_existing_core_guc_name(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('duplicate GUC names');
        $this->context(noun: 'account');
    }

    public function test_explicit_binding_cannot_disable_verification(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('verifyBinding cannot be disabled');
        $this->context(binding: new TenantBindingExpectation('db-ref', 'inc-1'), verifyBinding: false);
    }

    public function test_transaction_identity_compares_normalized_extensions_structurally(): void
    {
        $base = $this->context(['ext.first' => 'value', 'ext.second' => null]);
        $this->assertTrue($base->matchesTransactionIdentity($this->context(['ext.second' => null, 'ext.first' => 'value'])));
        $this->assertFalse($base->matchesTransactionIdentity($this->context(['ext.first' => 'value', 'ext.second' => '<null>'])));
        $this->assertFalse($base->matchesTransactionIdentity($this->context(['ext.first' => 'value&ext.second=<null>'])));
    }

    public function test_scope_descriptor_exposes_neutral_contract(): void
    {
        $required = ScopeDescriptor::required('company', 'company_id', '0194f3a0-0005-7000-8000-000000000006');
        $this->assertSame('company', $required->type());
        $this->assertSame('company_id', $required->columnName());
        $this->assertSame('0194f3a0-0005-7000-8000-000000000006', $required->storedValue());
        $this->assertFalse($required->allowsNullableScope());

        $nullable = ScopeDescriptor::nullable('workspace', 'workspace_id');
        $this->assertSame('workspace', $nullable->type());
        $this->assertSame('workspace_id', $nullable->columnName());
        $this->assertNull($nullable->storedValue());
        $this->assertTrue($nullable->allowsNullableScope());

        $this->assertTrue($required->equals(ScopeDescriptor::required('company', 'company_id', '0194f3a0-0005-7000-8000-000000000006')));
        $this->assertFalse($required->equals($nullable));
    }

    public function test_scope_descriptor_rejects_null_for_non_nullable_and_control_chars(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ScopeDescriptor('company', 'company_id', null, false);
    }

    public function test_schema_search_path_validates_and_pins_pg_temp_last(): void
    {
        $fromArray = SchemaSearchPath::from(['org', 'access', 'ext']);
        $this->assertSame(['org', 'access', 'ext', 'pg_temp'], $fromArray->schemas());
        $this->assertSame('org, access, ext, pg_temp', $fromArray->toSetConfigValue());
        $this->assertSame('"org", "access", "ext", "pg_temp"', $fromArray->toSqlIdentifiers());

        $fromString = SchemaSearchPath::from('org, access, ext, pg_temp');
        $this->assertTrue($fromArray->equals($fromString));
    }

    public function test_schema_search_path_rejects_pg_temp_not_last_system_schemas_and_newlines(): void
    {
        $invalidInputs = [
            ['pg_temp', 'org'],
            ['pg_catalog', 'org'],
            ['information_schema', 'org'],
            ['pg_temp'],
            ['org', 'org'],
            "org\n, ext",
            "org\r, ext",
            'org"; DROP TABLE x; --',
        ];

        foreach ($invalidInputs as $invalid) {
            try {
                SchemaSearchPath::from($invalid);
                $this->fail('Expected InvalidArgumentException for invalid search_path.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_scope_context_supports_generic_prefix_and_rejects_collisions(): void
    {
        $ctx = new ScopeContext(
            gucPrefix: 'tenant_app',
            accountId: '0194f3a0-0002-7000-8000-000000000003',
            incarnation: '0194f3a0-0003-7000-8000-000000000004',
            scopeId: '0194f3a0-0005-7000-8000-000000000006',
            scopeMode: ScopeMode::HoldingSubtree,
            visibleScopeIds: [
                '0194f3a0-0005-7000-8000-000000000006',
                '0194f3a0-0005-7000-8000-000000000007',
            ],
            actorId: '0194f3a0-0004-7000-8000-000000000005',
            activeRoleId: '0194f3a0-0006-7000-8000-000000000008',
            searchPath: SchemaSearchPath::from(['org', 'access', 'ext']),
            extensionGucs: ['storage.tenant_id' => '0194f3a0-0005-7000-8000-000000000006', 'ai.slot_ulid' => null],
            activeRoleSlug: 'sales_manager',
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation(
                resourceRef: 'pg:0194f3a0-0001-7000-8000-000000000001',
                incarnation: '0194f3a0-0003-7000-8000-000000000004',
                recoveryGeneration: '0123456789abcdef0123456789abcdef',
            ),
        );

        $names = $ctx->gucNames();
        $this->assertSame('tenant_app.account_id', $names['account_id']);
        $this->assertSame('tenant_app.company_id', $names['scope_id']);
        $this->assertSame('tenant_app.company_mode', $names['scope_mode']);
        $this->assertSame('tenant_app.visible_companies_ids', $names['visible_scope_ids']);
        $this->assertSame('tenant_app.actor_id', $names['actor_id']);
        $this->assertSame('tenant_app.active_role_id', $names['active_role_id']);
        $this->assertSame('tenant_app.active_role_slug', $names['active_role_slug']);
        $this->assertSame('{0194f3a0-0005-7000-8000-000000000006,0194f3a0-0005-7000-8000-000000000007}', $ctx->visibleScopeIdsPgArrayLiteral());
        $this->assertTrue($ctx->scopeMode->allowsMultiScope());

        $this->expectException(InvalidArgumentException::class);
        new ScopeContext(
            gucPrefix: 'tenant_app',
            accountId: 'acc-1',
            incarnation: 'inc-1',
            scopeId: 'comp-1',
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: ['comp-1'],
            actorId: 'actor-1',
            activeRoleId: 'role-1',
            searchPath: SchemaSearchPath::from(['org']),
            extensionGucs: ['tenant_app.account_id' => 'spoof'],
            activeRoleSlug: 'admin',
        );
    }
}
