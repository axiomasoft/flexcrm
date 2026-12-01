<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Tests\Contract;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\McpHub\Application\Services\AuthorizedToolCatalog;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use FlexCrm\Modules\McpHub\Contracts\McpIdentity;
use FlexCrm\Modules\McpHub\Contracts\McpPrincipal;
use FlexCrm\Modules\McpHub\Contracts\OperationInvoker;
use FlexCrm\Modules\McpHub\Infrastructure\Wire\WireCanonicalJson;
use FlexCrm\Modules\SaasBilling\Infrastructure\Mcp\SaasBillingReadMcpContributor;
use FlexCrm\Modules\TenantCommerce\Infrastructure\Mcp\TenantCommerceMcpContributor;
use PHPUnit\Framework\TestCase;
use stdClass;

final class TenantCommerceContractsAndMcpTest extends TestCase
{
    public function test_commerce_and_billing_mcp_boundary(): void
    {
        $root = dirname(__DIR__, 5);
        foreach ([
            'FlexCrm\\Modules\\McpHub\\' => '/modules/ai/McpHub/src/',
            'FlexCrm\\Modules\\SaasBilling\\' => '/modules/central/SaasBilling/src/',
        ] as $prefix => $path) {
            spl_autoload_register(static function (string $class) use ($prefix, $path, $root): void {
                if (str_starts_with($class, $prefix)) {
                    require_once $root.$path.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                }
            });
        }

        $commerce = new TenantCommerceMcpContributor();
        $billing = new SaasBillingReadMcpContributor();
        self::assertSame([], $commerce->descriptors(['base:plan']));
        $tools = [...$commerce->descriptors([TenantCommerceMcpContributor::SLOT]), ...$billing->descriptors()];
        $validator = new ToolSchemaValidator();
        $registry = new CanonicalToolRegistry($validator, new WireCanonicalJson(new JcsCanonicalizer()));
        $counts = [0, 0];
        foreach ($tools as $tool) {
            $registry->register($tool);
            $write = $tool->risk_class !== 'read';
            $counts[(int) $write]++;
            self::assertSame($write, $tool->requires_confirmation);
            self::assertSame($write, $tool->idempotency_required);
            self::assertSame($write ? 300 : null, $tool->confirmation_ttl_seconds);

            foreach (['tenantId', 'accountId', 'companyId', 'actorId', 'activeRoleId', 'scope', 'grants', 'hostScopeHash'] as $key) {
                foreach ([$key, strtoupper($key)] as $spelling) {
                    self::assertRejected($validator, $tool->input_schema, (object) [$spelling => 'forbidden']);
                    self::assertRejected($validator, $tool->input_schema, (object) ['lines' => [(object) [$spelling => 'forbidden']]]);
                }
            }
            self::assertRejected($validator, $tool->input_schema, (object) ['lines' => [(object) ['unit_price_minor' => 1.0]]]);
        }

        self::assertSame([5, 5], $counts);
        $convert = current(array_filter($tools, static fn (stdClass $tool): bool => $tool->name === 'commerce.convert_quote_to_order'));
        self::assertSame('at1:', $convert->idempotency_key_prefix);
        self::assertSame('jcs-sha256-v1', $convert->idempotency_algorithm);
        $invoker = $this->createStub(OperationInvoker::class);
        $invoker->method('supports')->willReturn(true);
        $catalog = new AuthorizedToolCatalog($registry, $invoker);
        $identity = new McpIdentity('account', 'incarnation', 'company', 'active', 'actor', 'role', 'owner', 1, 1, 1, 1);
        $capabilities = array_column($tools, 'required_capability');
        $allowed = array_column($tools, 'name');
        $features = ['ai.mcp.enabled', 'base:plan'];
        $inactive = new McpPrincipal($identity, 'human', null, $features, $capabilities, $allowed, $capabilities);
        $active = new McpPrincipal($identity, 'human', null, [...$features, TenantCommerceMcpContributor::SLOT],
            $capabilities, $allowed, $capabilities);
        self::assertSame(['billing_get_account_balance', 'billing_list_invoices'], array_keys($catalog->forPrincipal($inactive)));
        self::assertCount(10, $catalog->forPrincipal($active));
        self::assertEqualsCanonicalizing(array_column($tools, 'wire_name'), array_keys($registry->tools()));
        self::assertDoesNotMatchRegularExpression('/refund|aifina|admission|trf_overrides/', implode(' ', array_keys($registry->tools())));
        $generated = json_decode((string) file_get_contents($root.'/contracts/api/v1/mcp-catalog.generated.json'), flags: JSON_THROW_ON_ERROR);
        self::assertEqualsCanonicalizing($tools, array_values(array_filter(
            $generated->tools, static fn (stdClass $tool): bool => preg_match('/\A(?:commerce|billing)\./', $tool->name) === 1,
        )));
    }

    private static function assertRejected(ToolSchemaValidator $validator, stdClass $schema, stdClass $args): void
    {
        try {
            $validator->validate($args, $schema);
            self::fail('The MCP boundary accepted a forbidden argument.');
        } catch (McpFailure $failure) {
            self::assertContains($failure->getMessage(), ['boundary_parameter_forbidden', 'non_integer_number']);
        }
    }
}
