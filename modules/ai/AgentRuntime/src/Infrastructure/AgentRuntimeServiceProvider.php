<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure;

use AgenTools\Contracts\{LlmPort, ToolPort as SdkToolContract};
use FlexCrm\Modules\AgentRuntime\Application\Ports\{ConfirmationStore, DisclosureSanitizer, NameMorphology, OfflinePiiDetector, PiiMap, PiiTextDetector, RunStateStore, TenantKeys,
    ToolPolicyStore, ToolPort};
use FlexCrm\Modules\AgentRuntime\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Agentools\{PiiMaskingLlmPortDecorator, RegisteredToolPort, SdkToolPort};
use FlexCrm\Modules\AgentRuntime\Infrastructure\Pii\{LocalRussianNerDetector, MorphosNames, RussianIdentifierDetector};
use FlexCrm\Modules\AgentRuntime\Infrastructure\Repositories\{PostgresConfirmationRepository, PostgresPiiMapRepository,
    PostgresRunStateRepository, PostgresToolPolicyRepository};
use FlexCrm\Modules\AgentRuntime\Infrastructure\Security\{EchoLeakOutputSanitizer, SignedApprovalAuthenticator, TenantFileKeys};
use FlexCrm\Modules\AgentRuntime\Presentation\ApproveConfirmationController;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class AgentRuntimeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        AgentRuntimeBindings::register($this->app);
        foreach ([
            DisclosureSanitizer::class => EchoLeakOutputSanitizer::class,
            NameMorphology::class => MorphosNames::class,
            PiiTextDetector::class => RussianIdentifierDetector::class,
            ConfirmationStore::class => PostgresConfirmationRepository::class,
            PiiMap::class => PostgresPiiMapRepository::class,
            RunStateStore::class => PostgresRunStateRepository::class,
            ToolPolicyStore::class => PostgresToolPolicyRepository::class,
            ToolPort::class => RegisteredToolPort::class,
            SdkToolContract::class => SdkToolPort::class,
            LlmPort::class => PiiMaskingLlmPortDecorator::class,
        ] as $port => $adapter) {
            $this->app->scoped($port, $adapter);
        }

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

    public function boot(): void
    {
        Route::post('/api/v1/ai/confirmations/{previewId}/approve', ApproveConfirmationController::class)
            ->middleware('api')->name('ai.confirmations.approve');
    }
}
