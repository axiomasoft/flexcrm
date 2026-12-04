<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure;

use AgenTools\Contracts\{LlmPort, ToolPort as SdkToolContract};
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\AgentRuntime\Application\Ports\{ConfirmationStore, DisclosureSanitizer, NameMorphology, OfflinePiiDetector, PiiMap, PiiTextDetector, RunStateStore, TenantKeys, ToolPolicyStore, ToolExecutor};
use FlexCrm\Modules\AgentRuntime\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\AgentRuntime\Contracts\SmetaHostGateway;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Agentools\{PiiMaskingLlmPortDecorator, RegisteredToolExecutor, SdkToolExecutor};
use FlexCrm\Modules\AgentRuntime\Infrastructure\Pii\{LocalRussianNerDetector, MorphosNames, RussianIdentifierDetector};
use FlexCrm\Modules\AgentRuntime\Infrastructure\Repositories\{PostgresConfirmationRepository, PostgresPiiMapRepository, PostgresRunStateRepository, PostgresToolPolicyRepository};
use FlexCrm\Modules\AgentRuntime\Infrastructure\Security\{EchoLeakOutputSanitizer, SignedApprovalAuthenticator, TenantFileKeys};
use FlexCrm\Modules\AgentRuntime\Presentation\ApproveConfirmationController;
use FlexCrm\Modules\AgentRuntime\Presentation\SmetaWireController;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class AgentRuntimeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        AgentRuntimeBindings::register($this->app);
        $this->bindSmetaHost();
        $this->app->when(SmetaWireController::class)->needs(WireProtocol::class)->give(static fn (): WireProtocol =>
            new WireProtocol(new WireHeaderConfig('FlexCrm', 'ai',
                cells: ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], signatureSuffix: 'Context-Sig'),
                new MountedWireKeys(new FileSecrets((string) config('proxyma.policy.project_defaults.wire_key_directory')))));
        $this->registerScopedPorts();

        $this->app->scoped(CanonicalToolRegistry::class, static fn (Application $app) =>
            new CanonicalToolRegistry($app->tagged('agentools.tool_handlers')));
        $this->app->bind(TenantKeys::class, static fn () => new TenantFileKeys((string) config('agentools.pii_gateway.key_dir')));
        $this->app->bind(OfflinePiiDetector::class, static fn () => new LocalRussianNerDetector(
            (string) config('agentools.pii_gateway.ner_endpoint'), (string) config('agentools.pii_gateway.ner_host'),
        ));
        $this->app->bind(SignedApprovalAuthenticator::class, static fn (Application $app) => new SignedApprovalAuthenticator(
            $app->make(\FlexCrm\Modules\AgentRuntime\Application\Services\ArgumentsFingerprint::class),
            config('agentools.confirmation_gate'),
        ));
    }

    private function bindSmetaHost(): void
    {
        $smetaHost = config('agentools.host_bindings.smeta');
        if (is_string($smetaHost) && is_a($smetaHost, SmetaHostGateway::class, true)) {
            $this->app->scoped(SmetaHostGateway::class, $smetaHost);
        }
    }

    private function registerScopedPorts(): void
    {
        foreach ([
            DisclosureSanitizer::class => EchoLeakOutputSanitizer::class,
            NameMorphology::class => MorphosNames::class,
            PiiTextDetector::class => RussianIdentifierDetector::class,
            ConfirmationStore::class => PostgresConfirmationRepository::class,
            PiiMap::class => PostgresPiiMapRepository::class,
            RunStateStore::class => PostgresRunStateRepository::class,
            ToolPolicyStore::class => PostgresToolPolicyRepository::class,
            ToolExecutor::class => RegisteredToolExecutor::class,
            SdkToolContract::class => SdkToolExecutor::class,
            LlmPort::class => PiiMaskingLlmPortDecorator::class,
        ] as $port => $adapter) {
            $this->app->scoped($port, $adapter);
        }
    }

    public function boot(): void
    {
        Route::post(SmetaWireController::ANALYZE, [SmetaWireController::class, 'analyze'])
            ->name('ai.construction_ai.analyze_smeta_421pr');
        Route::post(SmetaWireController::VERIFY_MOUNT, [SmetaWireController::class, 'verifyMount'])
            ->name('ai.knowkit.verify_mount');
        Route::post(SmetaWireController::PROPOSE, [SmetaWireController::class, 'propose'])
            ->name('ai.construction_ai.propose_smeta_repair');

        Route::post('/api/v1/ai/confirmations/{previewId}/approve', ApproveConfirmationController::class)
            ->middleware('api')->name('ai.confirmations.approve');
    }
}
