<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure;

use AgenToolsPlatform\Laravel\Managed\HostBindings;
use FlexCrm\Modules\AgentRuntime\Contracts\{AgentAccessAuthority, ModelBackend, PiiNameSource, RunContext, RuntimeFailure};
use FlexCrm\Modules\AgentRuntime\Infrastructure\Agentools\{ManagedHostBindingsFactory, PiiMaskingModelTransport};
use Illuminate\Contracts\Foundation\Application;

final class AgentRuntimeBindings
{
    /** @template T of object
     *  @param class-string<T> $contract
     *  @return T
     */
    public static function resolve(Application $app, string $setting, string $contract): object
    {
        $type = $app['config']->get('agentools.host_bindings.'.$setting);
        if (!is_string($type) || $type === $contract || !is_a($type, $contract, true)) {
            throw new RuntimeFailure(503, 'agent_runtime_host_unavailable');
        }

        return $app->make($type);
    }

    public static function host(Application $app): HostBindings
    {
        $ports = self::resolve($app, 'platform_factory', ManagedHostBindingsFactory::class)->bindings();
        if ($ports->schema !== 'ai_agt' || !$ports->transport instanceof PiiMaskingModelTransport) {
            throw new RuntimeFailure(503, 'invalid_agentools_host_bindings');
        }

        return $ports;
    }

    public static function register(Application $app): void
    {
        $app->scoped(HostBindings::class, self::host(...));
        $app->scoped(AgentAccessAuthority::class, static fn (Application $app) => self::resolve($app, 'access', AgentAccessAuthority::class));
        $app->scoped(PiiNameSource::class, static fn (Application $app) => self::resolve($app, 'pii_names', PiiNameSource::class));
        $app->scoped(ModelBackend::class, static fn (Application $app) => self::resolve($app, 'metered_model', ModelBackend::class));
        $app->scoped(RunContext::class, static fn () => throw new RuntimeFailure(403, 'agent_run_required'));
    }
}
