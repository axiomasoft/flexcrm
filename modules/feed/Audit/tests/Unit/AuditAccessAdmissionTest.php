<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexCrm\Modules\Audit\Application\Erasure\Ports\ErasureJobs;
use FlexCrm\Modules\Audit\Application\Erasure\Services\SubjectErasureOrchestrator;
use FlexCrm\Modules\Audit\Domain\{ActiveAuditRole, AuditAccess};
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\OutboundWebhookBindings;
use FlexCrm\Modules\Audit\Presentation\Http\{AuditPrincipal, RequireAuditAccess};
use FlexCrm\Modules\Audit\Presentation\Http\Erasure\ErasureController;
use FlexCrm\Modules\Audit\Presentation\Http\Webhooks\WebhookController;
use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Http\{JsonResponse, Request};
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';

final class AuditAccessAdmissionTest extends TestCase
{
    public function testRequireAuditAccessAdaptsVerifiedAdmissionForWebhookAndErasureControllers(): void
    {
        $app = new Application();
        $app->instance('config', new Repository());
        $dbManager = $this->createStub(DatabaseManager::class);
        $dbManager->method('connection')->willReturn($this->createStub(\Illuminate\Database\ConnectionInterface::class));
        $app->instance(DatabaseManager::class, $dbManager);
        OutboundWebhookBindings::register($app);

        $scope = new ScopeContext(
            'flexcrm',
            F::ACCOUNT,
            F::INCARNATION,
            F::SCOPE,
            ScopeMode::Scoped,
            [F::SCOPE],
            F::ACTOR,
            F::ROLE,
            SchemaSearchPath::from(['feed', 'audit']),
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation('res', F::INCARNATION, '1'),
        );
        $role = new ActiveAuditRole($scope, F::ROLE, ['compliance.erasure.manage', 'integrations.webhook.manage']);
        $request = Request::create('/api/v1/erasure/requests/'.F::OPERATION_ID, 'GET');
        $request->attributes->set(ActiveAuditRole::class, $role);

        $middleware = new RequireAuditAccess($app->make(AuditPrincipal::class));
        $response = $middleware->handle($request, static fn (Request $req): JsonResponse => new JsonResponse([
            'admitted' => $req->attributes->get(AuditAccess::class) instanceof AuditAccess,
        ]));
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue(json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['admitted']);

        $jobs = $this->createMock(ErasureJobs::class);
        $jobs->expects(self::once())->method('job')->with($scope, F::OPERATION_ID)->willReturn([
            'id' => F::OPERATION_ID,
            'status' => 'running',
            'phase' => 2,
            'spaces_checked' => ['audit', 'feed'],
            'receipt_id' => null,
        ]);
        $erasureController = new ErasureController(
            $jobs,
            new SubjectErasureOrchestrator(
                $jobs,
                $this->createStub(\FlexCrm\Modules\Audit\Application\Erasure\Ports\ErasureParticipants::class),
                $this->createStub(\FlexCrm\Modules\Audit\Application\Erasure\Ports\FinalizeErasure::class),
            ),
            static fn (string $json): string => $json,
            $app->make(AuditPrincipal::class),
        );
        $erasureResponse = $erasureController->job($request, F::OPERATION_ID);
        self::assertSame(200, $erasureResponse->getStatusCode());

        $denied = Request::create('/api/v1/webhooks/subscriptions', 'GET');
        $denied->attributes->set(ActiveAuditRole::class, new ActiveAuditRole($scope, F::ROLE, ['audit.log.view']));
        $webhookController = $app->make(WebhookController::class);
        $deniedResponse = $webhookController->subscriptions($denied);
        self::assertSame(403, $deniedResponse->getStatusCode());

        try {
            $erasureController->job($denied, F::OPERATION_ID);
            self::fail('Erasure controller admitted a principal without compliance.erasure.manage.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
        }
    }
}
