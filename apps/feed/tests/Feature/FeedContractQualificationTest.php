<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Feed;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Audit\Infrastructure\Mcp\AuditMcpToolContributor;
use FlexCrm\Modules\Feed\Infrastructure\Mcp\FeedMcpToolContributor;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

final class FeedContractQualificationTest extends TestCase
{
    public function testFrozenMcpDescriptorsMatchContributorsAndCanonicalHashes(): void
    {
        $root = dirname(__DIR__, 4);
        $schema = json_decode(file_get_contents($root.'/contracts/_shared/mcp-tool-descriptor.schema.json'), flags: JSON_THROW_ON_ERROR);
        $catalog = json_decode(file_get_contents($root.'/contracts/comms/mcp-tools.json'), flags: JSON_THROW_ON_ERROR);
        $catalog = array_values(array_filter($catalog, static fn (object $tool): bool => $tool->owner_cell === 'feed'));
        self::assertCount(16, $catalog);
        $names = array_column($catalog, 'name');
        self::assertCount(16, array_unique($names));
        self::assertContains('soc.acknowledge_announcement', $names);

        $validator = new Validator();
        $jcs = new JcsCanonicalizer();
        foreach ($catalog as $descriptor) {
            self::assertSame(str_replace('.', '_', $descriptor->name), $descriptor->wire_name);
            $unsigned = clone $descriptor;
            unset($unsigned->contract_hash);
            self::assertSame($descriptor->contract_hash,
                'jcs-sha256-v1:'.hash('sha256', $jcs->canonicalize(json_encode($unsigned, JSON_THROW_ON_ERROR), true)));
            self::assertTrue($validator->validate($descriptor, $schema)->isValid(), $descriptor->name);
        }
        $contributors = [(new FeedMcpToolContributor())(), (new AuditMcpToolContributor())()];
        self::assertSame($names, array_column(array_merge(...$contributors), 'name'));
    }

    public function testWireConsumersMatchTheServiceManifest(): void
    {
        $root = dirname(__DIR__, 4);
        $service = json_decode(file_get_contents($root.'/apps/feed/service.json'), true, flags: JSON_THROW_ON_ERROR);
        $wire = json_decode(file_get_contents($root.'/contracts/comms/wire.json'), true, flags: JSON_THROW_ON_ERROR);
        $inbound = array_filter($wire['operations'], static fn (array $op): bool => ($op['owner_cell'] ?? null) === 'feed');
        self::assertEqualsCanonicalizing($service['provides']['http'], array_column($inbound, 'name'));
        $outbound = array_filter($wire['operations'], static fn (array $op): bool =>
            in_array('feed', $op['consumer_cells'] ?? [], true));
        self::assertEqualsCanonicalizing($service['consumes']['http'], array_column($outbound, 'name'));
    }

    public function testRoutesExposeErasureThroughRestAndWire(): void
    {
        $previous = Application::getInstance();
        $app = new Application(dirname(__DIR__, 2));
        try {
            $app->instance('config', new Repository());
            $router = $app->make(Router::class);
            $router->prefix('api')->group(dirname(__DIR__, 2).'/routes/api.php');
            $id = '0194f3a0-0004-7000-8000-000000000005';
            foreach ([
                ['/api/v1/erasure/requests/'.$id, 'GET', 'ErasureController@job'],
                ['/internal/v1/comms/erase-subject-data', 'POST', 'EraseSubjectWireController@__invoke'],
            ] as [$path, $method, $action]) {
                $route = $router->getRoutes()->match(Request::create($path, $method));
                self::assertStringEndsWith($action, $route->getActionName());
            }
        } finally {
            Application::setInstance($previous);
        }
    }
}
