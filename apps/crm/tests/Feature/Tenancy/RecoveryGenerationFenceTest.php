<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Tenancy;

use App\Tenancy\OrgScopeFacility;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\QueueContextBoundary;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\Tenancy\QueueBoundaryFactory;
use FlexChassis\Runtime\Tenancy\RecoveryGenerationFence;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Selection;
use Tenant\Enums\ContextKind;

require_once __DIR__.'/SafeTenantRuntimeL1L2Test.php';

final class RecoveryGenerationFenceTest extends RuntimeTestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testARepublishedAnchorGenerationFencesAColdHttpRequest(): void
    {
        $app = $this->bootRuntime(static fn () => self::fail('A fenced route must never open a PDO.'));
        $this->republishAnchorGeneration($app['cache']->store('central'));
        $app['router']->get('/_fenced', static fn () => self::fail('A fenced HTTP handler ran.'));
        $request = Request::create('/_fenced');
        $request->attributes->set(Selection::class, $this->selection());
        $response = $app->make(Kernel::class)->handle($request);
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        $problem = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('fenced_recovery_generation', $problem['error_code']);
        self::assertSame(503, $problem['status']);
        self::assertTrue($problem['retryable']);
        self::assertSame(ContextKind::Missing, $app->make(TenantRuntime::class)->current()->kind);
    }

    public function testPublishedAnchorOrQueuedGenerationDriftFencesTheWorker(): void
    {
        $pdo = $this->markerPdo(role: 'crm_core_worker');
        $app = $this->bootRuntime(static fn () => $pdo, 'crm_core_worker');
        $runtime = $app->make(TenantRuntime::class);
        $hygiene = $app->make(ConnectionHygiene::class);
        [$registry, $directory] = $this->signedRegistry($hygiene);
        try {
            $app->instance(QueueRegistry::class, $registry);
            $app->make(QueueBoundaryFactory::class)->register('tenant.fence', fn () => $this->selection(),
                static fn () => self::fail('A fenced worker handler ran.'));
            $boundary = new QueueContextBoundary($registry, $hygiene);
            $this->assertWorkerFenced($boundary, $registry->seal('tenant.fence', ['recovery_generation' => str_repeat('a', 32)]));
            $this->republishAnchorGeneration($app['cache']->store('central'));
            $this->assertWorkerFenced($boundary, $registry->seal('tenant.fence', ['recovery_generation' => self::GENERATION]));
        } finally {
            $this->removeKeys($directory);
        }
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
        self::assertFalse($app->bound(OrgScopeFacility::ACTIVE));
    }

    private function republishAnchorGeneration(\Illuminate\Contracts\Cache\Repository $cache): void
    {
        $key = 'tenant-route:v1:'.self::ACCOUNT;
        $record = $cache->get($key);
        // Simulates the Control Plane publishing the advanced anchor ahead of the tenant marker and route signature.
        $record['recovery_generation'] = str_repeat('b', 32);
        $cache->put($key, $record);
    }

    private function assertWorkerFenced(QueueContextBoundary $boundary, string $envelope): void
    {
        try {
            $boundary->run($envelope);
            self::fail('A stale generation crossed the worker boundary.');
        } catch (RecoveryGenerationFence $failure) {
            self::assertSame(503, $failure->getStatusCode());
            self::assertSame(RecoveryGenerationFence::CODE, $failure->getMessage());
        }
    }
}
