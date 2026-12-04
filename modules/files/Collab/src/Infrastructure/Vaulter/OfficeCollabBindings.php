<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Vaulter;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Server\WireKernel;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\Collab\Application\Revocation\Services\FourVectorPermissionVersionService;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Vaulter\Collaboration\Configuration\CollaborationOptions;
use Vaulter\Collaboration\Contracts\HostUserResolver;
use Vaulter\Collaboration\Drain\DrainState;
use Vaulter\Collaboration\Persistence\CommandJournal;
use Vaulter\Collaboration\Persistence\UpdateLog;
use Vaulter\Collaboration\Revocation\ControlTransport;
use Vaulter\Collaboration\Revocation\PermissionVersionSink;

final class OfficeCollabBindings
{
    public static function configure(Application $app): void
    {
        $config = $app->make('config');
        $config->set('vaulter.modules.collaboration', true);
        $config->set('vaulter.routes.middleware.hub', [
            HubCollaborationAdmission::class,
            ...$config->get('vaulter.routes.middleware.hub', []),
        ]);
        $config->set('vaulter.routes.middleware.authenticated', [
            ...$config->get('vaulter.routes.middleware.authenticated', []),
            RejectLegacyCollaborationToken::class,
        ]);
        $config->set('database.redis.collab_control', [
            ...$config->get('database.redis.default', []),
            'prefix' => '',
            'options' => ['prefix' => ''],
            'timeout' => 0.25,
            'read_timeout' => 0.25,
        ]);
        $config->set('database.redis.collab_policy_events', [
            ...$config->get('database.redis.central', []),
            'read_timeout' => -1,
        ]);
    }

    public static function integrate(Application $app): void
    {
        $app->when(CollaborationTariffPolicy::class)->needs(FileSecrets::class)->give(static fn () =>
            new FileSecrets('/run/secrets/files/tariffler-ed25519'));
        $app->bind(HostUserResolver::class, FilesCollaborationUserResolver::class);
        $app->bind(PermissionVersionSink::class, CollaborationPermissionSink::class);
        $app->bind(ControlTransport::class, CollaborationControlTransport::class);
        $app->extend(LegalHoldRepository::class, static fn (LegalHoldRepository $holds, Application $app): LegalHoldRepository =>
            new PublishCollaborationLegalHold($holds, $app->make(OfficeFilesTransactionContext::class),
                $app->make(DatabaseManager::class), $app->make(FourVectorPermissionVersionService::class)));
        $app->when([UpdateLog::class, CommandJournal::class])->needs(DrainState::class)
            ->give(static fn (Application $app): DrainState => CollaborationDrainSnapshot::forHub(
                $app->make(Factory::class),
                $app->make(CollaborationOptions::class),
                $app->make(Request::class)->attributes->get(HubCollaborationDispatch::DRAIN_CHECKED) === true,
            ));
    }

    public static function wireKernel(
        Application $app,
        Request $request,
        AuthorizerInterface $authorizer,
        EpochFenceReaderInterface $fence,
    ): WireKernel {
        return new WireKernel(
            new WireProtocol(new WireHeaderConfig('FlexCrm', 'files', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig'),
                new MountedWireKeys(new FileSecrets('/run/secrets/files/wire'))),
            $app->make(DatabaseManager::class)->connection('pgsql'),
            new WireCommandStore('files', 'files_wire_commands', false),
            $authorizer,
            $fence,
            static function (WireCall $call) use ($request): ScopeContext {
                $scope = $request->attributes->get(ScopeContext::class);
                if (!$scope instanceof ScopeContext) {
                    throw new WireError('invalid_tenant_binding', 403, 'A verified Files tenant binding is required.');
                }

                return OfficeFilesTransactionContext::forCompany($scope);
            },
        );
    }
}
