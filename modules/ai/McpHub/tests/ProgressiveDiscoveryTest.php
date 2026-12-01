<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Tests;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\ProgressiveToolContributor;
use FlexCrm\Modules\McpHub\Application\Services\PromptCacheCompiler;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Infrastructure\Wire\WireCanonicalJson;
use PHPUnit\Framework\TestCase;
use stdClass;

final class ProgressiveDiscoveryTest extends TestCase
{
    public function testTenHydrationsPreservePinnedToolsAndExistingMessages(): void
    {
        $jcs = new JcsCanonicalizer();
        $registry = new CanonicalToolRegistry(new ToolSchemaValidator(), new WireCanonicalJson($jcs));
        foreach ((new ProgressiveToolContributor())->descriptors() as $descriptor) {
            $registry->register($descriptor);
        }
        $cohort = [];
        for ($i = 1; $i <= 6; ++$i) {
            $name = 'kb.read_item_'.$i;
            $registry->register((object) [
                'name' => $name, 'description' => 'Read a catalog item available to the active role.',
                'risk_class' => 'read', 'required_capability' => 'kb.items.read',
                'input_schema' => (object) [
                    'type' => 'object', 'additionalProperties' => false, 'properties' => new stdClass(),
                ],
            ]);
            $cohort[] = str_replace('.', '_', $name);
        }
        $compiler = new PromptCacheCompiler(['sales' => array_slice($cohort, 0, 5)]);
        $authorized = $registry->tools();
        $tail = $authorized['kb_read_item_6'];
        $system = [['type' => 'text', 'text' => 'Static instructions']];
        $messages = [];

        $tools = $compiler->definitions($authorized, 'sales', true);
        $first = $compiler->withCacheBreakpoints($tools, $system, $messages, null);
        $stablePrefix = json_encode($first['tools'], JSON_THROW_ON_ERROR);
        self::assertCount(8, $compiler->pinned($authorized, 'sales'));
        self::assertSame('1h', $first['tools'][7]['cache_control']['ttl']);
        self::assertTrue($first['tools'][8]['defer_loading']);
        self::assertArrayNotHasKey('cache_control', $first['tools'][8]);
        self::assertSame('1h', $first['system'][0]['cache_control']['ttl']);
        $compiled = $first;
        for ($turn = 1; $turn <= 10; ++$turn) {
            $previous = $compiled['messages'];
            $messages = $compiler->appendHydration($previous, $tail, 'tool-'.$turn);
            self::assertSame($previous, array_slice($messages, 0, -1));
            self::assertSame('tool-'.$turn, $messages[$turn - 1]['content'][0]['tool_use_id']);

            $compiled = $compiler->withCacheBreakpoints($compiled['tools'], $compiled['system'], $messages, 0);
            self::assertSame($stablePrefix, json_encode($compiled['tools'], JSON_THROW_ON_ERROR));
            self::assertSame($first['system'], $compiled['system']);
            self::assertSame('5m', $compiled['messages'][0]['content'][0]['cache_control']['ttl']);
            if ($turn > 1) {
                self::assertSame('5m', $compiled['messages'][$turn - 2]['content'][0]['cache_control']['ttl']);
            }
            self::assertSame($turn < 3 ? 3 : 4, substr_count(json_encode($compiled, JSON_THROW_ON_ERROR), '"cache_control"'));
            if ($turn > 3) {
                self::assertArrayNotHasKey('cache_control', $compiled['messages'][$turn - 3]['content'][0]);
            }
        }
    }
}
