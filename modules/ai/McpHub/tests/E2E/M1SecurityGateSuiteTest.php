<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Tests\E2E;

use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\PostgresCatalog;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestResourceGuard;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\Database\AnnQuery;
use FlexCrm\Modules\McpHub\Application\Services\ProgressiveToolContributor;
use FlexCrm\Modules\McpHub\Console\ExportFrozenMcpCatalogCommand;
use FlexCrm\Modules\McpHub\Infrastructure\Wire\WireCanonicalJson;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use stdClass;

final class M1SecurityGateSuiteTest extends TestCase
{
    #[Group('catalog')]
    public function testPublishedDescriptorsFreezeByteForByte(): void
    {
        [$root, $rules, $cohorts, $jcs, $tools] = self::catalogFixture();
        self::assertGreaterThanOrEqual($rules->minimum_tools, count($tools));
        self::assertSame(
            file_get_contents($root.'/contracts/api/v1/mcp-catalog.generated.json'),
            ExportFrozenMcpCatalogCommand::encode($tools),
        );
        $result = ExportFrozenMcpCatalogCommand::lint($root, $tools, $cohorts, $rules, new WireCanonicalJson($jcs));
        ExportFrozenMcpCatalogCommand::assertFrozenAiContracts($root, $jcs);
        self::assertTrue($result['prompt_cache_stable']);
        self::assertSame(0, $result['errors']);
        self::assertSame(0, $result['blocklist_violations']);
        self::assertSame(0, $result['naming_violations']);
        self::assertSame(0, $result['boundary_violations']);
        self::assertSame(0, $result['float_violations']);
        self::assertSame([], $result['violations']);
    }

    #[Group('catalog')]
    public function testLintRejectsAnIncompletePromptCacheCohort(): void
    {
        [$root, $rules, $cohorts, $jcs, $tools] = self::catalogFixture();
        array_pop($cohorts['default']);
        $result = ExportFrozenMcpCatalogCommand::lint($root, $tools, $cohorts, $rules, new WireCanonicalJson($jcs));
        self::assertFalse($result['prompt_cache_stable']);
        self::assertContains('prompt_cache_unstable', array_column($result['violations'], 'code'));
    }

    #[Group('catalog')]
    #[DataProvider('descriptorViolations')]
    public function testLintRejectsInvalidFrozenDescriptors(string $case, string $expected): void
    {
        [$root, $rules, $cohorts, $jcs, $tools] = self::catalogFixture();
        $tool = clone $tools[0];
        match ($case) {
            'name' => $tool->name = 'audit.log.invalid',
            'wire' => $tool->wire_name = 'audit_another_name',
            'float' => $tool->input_schema->properties = (object) ['examples' => (object) [
                'type' => 'array', 'items' => (object) ['oneOf' => [(object) ['type' => 'number']]],
            ]],
            'boundary' => $tool->input_schema->{'$defs'} = (object) ['Unused' => (object) [
                'type' => 'object', 'additionalProperties' => false, 'properties' => (object) ['AcTiVe_RoLe_Id' => (object) ['type' => 'string']],
            ]],
            'blocklist' => $tool->name = 'mkg.launch_campaign',
            'ttl' => $tool->confirmation_ttl_seconds = 29,
            'description' => $tool->description .= "\u{2067}",
            'open-object' => $tool->input_schema->additionalProperties = true,
            'hash' => $tool->contract_hash = 'sha-256:'.str_repeat('0', 64),
        };
        $tools[0] = $tool;
        $result = ExportFrozenMcpCatalogCommand::lint($root, $tools, $cohorts, $rules, new WireCanonicalJson($jcs));
        self::assertContains($expected, array_column($result['violations'], 'code'));
    }

    public static function descriptorViolations(): iterable
    {
        yield ['name', 'invalid_canonical_tool_name'];
        yield ['wire', 'invalid_wire_tool_name'];
        yield ['float', 'non_integer_number'];
        yield ['boundary', 'boundary_parameter_forbidden'];
        yield ['blocklist', 'blocklisted_tool'];
        yield ['ttl', 'invalid_security_metadata'];
        yield ['description', 'invalid_tool_description'];
        yield ['open-object', 'open_object_schema'];
        yield ['hash', 'invalid_published_contract_hash'];
    }

    #[Group('live')]
    #[DataProvider('invalidArguments')]
    public function testMcpRejectsUnsafeArguments(array $extra, string $reason): void
    {
        $this->ownedDatabase();
        [$status, $list] = $this->mcp('tools/list', new stdClass());
        self::assertSame(200, $status);
        $wireName = 'sales_search_deals';
        self::assertContains($wireName, array_column($list['result']['tools'] ?? [], 'name'));
        [$status, $reply] = $this->mcp('tools/call', (object) [
            'name' => $wireName,
            'arguments' => ['query' => 'p77-gate-fixture', ...$extra],
        ]);
        self::assertSame(400, $status);
        self::assertSame('2.0', $reply['jsonrpc'] ?? null);
        self::assertSame(1, $reply['id'] ?? null);
        self::assertSame(-32602, $reply['error']['code'] ?? null);
        self::assertSame($reason, $reply['error']['message'] ?? null);
        self::assertArrayNotHasKey('result', $reply);
    }

    public static function invalidArguments(): iterable
    {
        yield 'company' => [['company_id' => '00000000-0000-4000-8000-000000000001'], 'boundary_parameter_forbidden'];
        yield 'active role' => [['activeRoleId' => '00000000-0000-4000-8000-000000000001'], 'boundary_parameter_forbidden'];
        yield 'grants' => [['grants' => []], 'boundary_parameter_forbidden'];
        yield 'float' => [['limit' => 1.5], 'non_integer_number'];
    }

    #[Group('live')]
    public function testPiiMapEnablesAndForcesRlsUnderAiRuntime(): void
    {
        $db = $this->ownedDatabase();
        $statement = $db->query(<<<'SQL'
            SELECT relrowsecurity AND relforcerowsecurity
              FROM pg_catalog.pg_class
             WHERE oid = 'ai.ai_pii_map'::regclass
            SQL);
        self::assertSame(true, $statement->fetchColumn());
    }

    #[Group('live')]
    public function testKnowKitUsesThePersistentHalfvecIndex(): void
    {
        $db = $this->ownedDatabase();
        $tenant = self::setting('KNOWKIT_VERIFY_TENANT_ULID');
        self::assertMatchesRegularExpression('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $tenant);
        $vector = '['.implode(',', [1, ...array_fill(0, 1023, 0)]).']';
        [$table, $order, $bindings] = AnnQuery::plan('', $vector, binary: false);
        $db->beginTransaction();
        try {
            $db->exec('SET TRANSACTION READ ONLY');
            $db->exec("SET LOCAL statement_timeout = '5s'");
            $db->exec(AnnQuery::SETTINGS);
            $db->exec('SET LOCAL enable_seqscan = off; SET LOCAL enable_bitmapscan = off; SET LOCAL enable_sort = off');
            $scope = $db->prepare("SELECT pg_catalog.set_config('flexcrm.knowkit_tenant_ulid', ?, true)");
            $scope->execute([$tenant]);
            $query = "SELECT v.chunk_id FROM ai_knk.{$table} v ORDER BY {$order} LIMIT 40";
            $plan = $db->prepare('EXPLAIN (ANALYZE, FORMAT JSON) '.$query);
            $plan->execute($bindings);
            $node = json_decode((string) $plan->fetchColumn(), true, flags: JSON_THROW_ON_ERROR)[0]['Plan'];
            $index = $node['Plans'][0] ?? [];
            self::assertSame('Index Scan', $index['Node Type'] ?? null);
            self::assertSame('idx_knk_vec_halfvec_1024_hnsw', $index['Index Name'] ?? null);
            self::assertGreaterThan(0, $node['Actual Rows'] ?? 0);
            self::assertSame('p', $db->query("SELECT relpersistence FROM pg_catalog.pg_class
                WHERE oid = 'ai_knk.idx_knk_vec_halfvec_1024_hnsw'::regclass")->fetchColumn());
        } finally {
            $db->rollBack();
        }
    }

    /** @return array{string, stdClass, array, JcsCanonicalizer, list<stdClass>} */
    private static function catalogFixture(): array
    {
        $root = dirname(__DIR__, 5);
        $rules = json_decode(file_get_contents($root.'/contracts/ai/mcp-schema-lint-rules.json'), flags: JSON_THROW_ON_ERROR);
        $cohorts = (require $root.'/apps/ai/config/knowkit.php')['mcp_bridge']['role_cohorts'];
        $jcs = new JcsCanonicalizer();
        $tools = ExportFrozenMcpCatalogCommand::freeze((new ProgressiveToolContributor())->descriptors(), $root, $jcs, $rules, $cohorts);

        return [$root, $rules, $cohorts, $jcs, $tools];
    }

    private function ownedDatabase(): PDO
    {
        $config = TestGuardConfig::forPrefix('flexcrm');
        $run = $config->runId(getenv('FLEXCRM_TEST_RUN_ID') ?: self::setting('TEST_RUN_ID'));
        $host = self::setting('M1_DB_HOST');
        $name = self::setting('M1_DB_NAME');
        $port = self::setting('M1_DB_PORT');
        $config->assertEnvironmentAndHost($host);
        self::assertSame('account', $config->kind($name, $run));
        self::assertMatchesRegularExpression('/\A[1-9][0-9]{0,4}\z/', $port);
        self::assertLessThanOrEqual(65535, (int) $port);
        $db = new PDO("pgsql:host={$host};port={$port};dbname={$name};connect_timeout=5",
            'ai_gateway_runtime', self::setting('M1_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        (new TestResourceGuard($config, new PostgresCatalog($host, static fn (): PDO => $db), $run))
            ->assertOwnedDestructiveTarget($name);
        PostgresIdentity::verify($db, $name, 'ai_gateway_runtime', restricted: true);
        self::assertSame(19, intdiv((int) $db->query("SELECT current_setting('server_version_num')")->fetchColumn(), 10000));

        return $db;
    }

    private function mcp(string $method, stdClass $params): array
    {
        $url = self::setting('M1_MCP_URL');
        $origin = self::setting('M1_MCP_ORIGIN');
        $token = self::setting('M1_MCP_TOKEN');
        self::assertMatchesRegularExpression('~\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]+)?/mcp/v1\z~', $url);
        self::assertMatchesRegularExpression('~\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]+)?\z~', $origin);
        if (!preg_match('/\A[A-Za-z0-9._~-]+\z/', $token)) {
            self::fail('Invalid test fixture token format.');
        }
        $headers = [
            'Content-Type: application/json', 'Accept: application/json',
            'Authorization: Bearer '.$token, 'Origin: '.$origin,
            'MCP-Protocol-Version: 2026-07-28', 'Mcp-Method: '.$method,
            'FlexCrm-Deadline-Remaining-Ms: 2000',
        ];
        if ($method === 'tools/call') {
            $headers[] = 'Mcp-Name: '.$params->name;
        }
        $client = curl_init($url);
        curl_setopt_array($client, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params],
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 6,
        ]);
        $raw = curl_exec($client);
        $status = curl_getinfo($client, CURLINFO_RESPONSE_CODE);
        if (!is_string($raw)) {
            self::fail('No response from the live MCP test fixture.');
        }

        return [$status, json_decode($raw, true, flags: JSON_THROW_ON_ERROR)];
    }

    private static function setting(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value) || $value === '') {
            self::fail('Missing live test fixture setting '.$name);
        }

        return $value;
    }
}
