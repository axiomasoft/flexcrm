<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\Tenancy\{CellTenantBinding, CellTenantRuntimeFactory, ScopeFacility};
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tenant\Contracts\Runtime\ParticipantFactory;
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Data\Context\{Purpose, Selection};
use Tenant\Enums\ParticipantStage;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Verification\StaleRoute;
use Tenant\Laravel\Data\ResourceDescriptor;

final class CellTenantRuntimeFactoryTest extends TestCase
{
    private const string ACCOUNT = '0194f3a0-0001-7000-8000-000000000001';
    private const string GENERATION = '0123456789abcdef0123456789abcdef';

    public function testDatabaseFacetOnlyEntersTheOptInRuntimeAndRestores(): void
    {
        $app = new Container();
        $binding = new CellTenantBinding(self::ACCOUNT, 'v1', 'pg:test', self::GENERATION);
        $selection = $binding->toSelection();
        $purpose = new Purpose('tenant:queue');
        $resource = new ResourceDescriptor(['driver' => 'pgsql'], 'test:', '/test', '/test', '/test', [
            'recovery_generation' => self::GENERATION, 'signed_route' => ['recovery_generation' => self::GENERATION],
        ]);
        CellTenantRuntimeFactory::buildRuntime(fn () => $binding)->run($selection, $purpose,
            static fn () => self::assertFalse($app->bound('active')));
        $runtime = CellTenantRuntimeFactory::buildRuntime(fn () => $binding,
            static function (Selection $input, Purpose $use, CellTenantBinding $verified) use ($selection, $purpose, $binding, $resource) {
                self::assertSame([$selection, $purpose, $binding], [$input, $use, $verified]);

                return $resource;
            }, $this->participant($app));
        $runtime->run($selection, $purpose, static fn () => self::assertSame($resource, $app->make('active')->resource));
        self::assertFalse($app->bound('active'));
        $this->expectException(StaleRoute::class);
        $runtime->run((new CellTenantBinding(self::ACCOUNT, 'v1', 'pg:test', 'stale'))->toSelection(), $purpose,
            static fn () => self::fail('Stale deployment entered.'));
    }

    public function testNoPartialConfigurationOrBindingReplacement(): void
    {
        $app = new Container();
        $binding = new CellTenantBinding(self::ACCOUNT, 'v1', 'pg:test', self::GENERATION);
        $invalid = static fn () => [CellTenantRuntimeFactory::BINDING_CAPABILITY => $binding];
        $participant = $this->participant($app);
        foreach ([[$invalid, null], [null, $participant]] as [$resolver, $declaration]) {
            try {
                CellTenantRuntimeFactory::buildRuntime(fn () => $binding, $resolver, $declaration);
                self::fail('Partial configuration accepted.');
            } catch (InvalidArgumentException) {
                self::assertFalse($app->bound('active'));
            }
        }
        $this->expectException(ContextDenied::class);
        CellTenantRuntimeFactory::buildRuntime(fn () => $binding, $invalid, $participant)->run(
            $binding->toSelection(), new Purpose('tenant:http'), static fn () => self::fail('Invalid facet admitted.'));
    }

    private function participant(Container $app): ParticipantDeclaration
    {
        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $factory = $this->createStub(ParticipantFactory::class);
        $factory->method('create')->willReturn(new ScopeFacility($app, new ConnectionHygiene($db), 'active', static function (): void {}));

        return new ParticipantDeclaration('test:scope', 1, ParticipantStage::Product, [], [], [], [], [], null, $factory);
    }
}
