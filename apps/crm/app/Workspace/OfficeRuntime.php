<?php

declare(strict_types=1);

namespace App\Workspace;

use Composer\Autoload\ClassLoader;
use FlexCrm\Modules\Collab\Infrastructure\Workspace\CompanyProfile;
use FlexCrm\Modules\Collab\Infrastructure\Workspace\CompanyTenant;
use FlexCrm\Modules\Collab\Infrastructure\Workspace\OfficeAccess;
use FlexCrm\Modules\DocumentVault\Infrastructure\Workspace\DocumentAssistant;
use FlexCrm\Modules\DocumentVault\Infrastructure\Workspace\LocalDocumentAssistant;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Vaulter\Collaboration\Contracts\HostUserResolver;
use Vaulter\Collaboration\VaulterCollaborationServiceProvider;
use Vaulter\Documents\VaulterDocumentsServiceProvider;
use Vaulter\Drive\VaulterDriveServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\VaulterServiceProvider;

final class OfficeRuntime
{
    public const HUB = '/internal/v1/collaboration/hub/';

    public static function enabled(Application $app): bool
    {
        return $app->environment('local') && (bool) getenv('DEV_WORKSPACE_DB_PASSWORD');
    }

    /** The local stack and dependency checks resolve the same owner adapters, even with cached routes. */
    public static function registerAdapters(bool $office): void
    {
        $root = dirname(__DIR__, 4);
        $loader = new ClassLoader;
        foreach (['Provisioning' => 'central', 'Messenger' => 'messenger', 'DocumentVault' => 'files', 'Collab' => 'files'] as $module => $cell) {
            $loader->addPsr4("FlexCrm\\Modules\\{$module}\\Infrastructure\\Workspace\\", "$root/modules/$cell/$module/src/Infrastructure/Workspace");
        }
        $messenger = require $root.'/apps/messenger/vendor/composer/autoload_psr4.php';
        $loader->addPsr4('Chatom\\', $messenger['Chatom\\']);
        $files = require $root.'/apps/files/vendor/composer/autoload_psr4.php';
        if (! $office) {
            $loader->addPsr4('Vaulter\\', $files['Vaulter\\']);
            $loader->addPsr4('Vaulter\\Drive\\', $files['Vaulter\\Drive\\']);
        } else {
            $loader->addPsr4('FlexCrm\\Modules\\Collab\\Infrastructure\\Vaulter\\', $root.'/modules/files/Collab/src/Infrastructure/Vaulter');
            foreach ($files as $prefix => $dirs) {
                if (! str_starts_with($prefix, 'FlexCrm\\') && ! str_starts_with($prefix, 'App\\')) {
                    $loader->setPsr4($prefix, $dirs);
                }
            }
        }
        $loader->register();
    }

    /** Local HTTP only. Keep the Files package graph out of other CRM requests and commands. */
    public static function register(Application $app): void
    {
        if (! self::enabled($app) || $app->runningInConsole()) {
            return;
        }
        $path = $app->make(Request::class)->getPathInfo();
        $hub = str_starts_with($path, self::HUB);
        if (! $hub && ! str_starts_with($path, '/api/v1/ui/workspace/')) {
            return;
        }
        $office = $hub || in_array(basename($path), [...WorkspaceController::DISK, 'project', 'employee'], true);
        self::registerAdapters($office);
        if ($path === '/api/v1/ui/workspace/document-ai') {
            $app->bindIf(DocumentAssistant::class, LocalDocumentAssistant::class);
        }
        if (! $office) {
            return;
        }

        $files = dirname(__DIR__, 4).'/apps/files';
        $secret = file_get_contents('/key/webhook');
        if ($secret === false || trim($secret) === '') {
            throw new \RuntimeException('Missing local Workspace webhook key.');
        }
        $settings = $app->make(Repository::class);
        if (in_array($path, ['/api/v1/ui/workspace/document-comment', '/api/v1/ui/workspace/document-reply',
            '/api/v1/ui/workspace/document-resolve'], true)) {
            // The local stack has no broadcast channel for these events. Clients
            // refresh the durable thread via the workspace API and BroadcastChannel.
            $settings->set('queue.connections.workspace_comments', ['driver' => 'null']);
            $settings->set('queue.default', 'workspace_comments');
        }
        $config = require $files.'/config/vaulter.php';
        unset($config['modules']['webhooks']);
        $config['modules']['collaboration'] = true;
        $config['tenancy']['resolver'] = CompanyTenant::class;
        $config['database']['connection'] = 'workspace_files';
        $drive = require $files.'/vendor/axiomasoft/vaulter-drive/config/vaulter-drive.php';
        $drive['profiles']['providers'][] = CompanyProfile::class;
        $drive['access']['permission_drivers']['workspace'] = OfficeAccess::class;
        $collaboration = require $files.'/config/vaulter-collaboration.php';
        $collaboration['drain']['cache_store'] = 'central';
        $collaboration['hub'] = [
            'jwt_keys' => ['workspace' => hash_hmac('sha256', 'workspace:vaulter:room', $settings->get('app.key'))],
            'jwt_active_kid' => 'workspace',
            'webhook_secret' => trim($secret),
            'token_ttl' => 40,
            'clock_skew' => 3,
        ] + $collaboration['hub'];
        $settings->set([
            'packman.schema.auto_load_migrations' => false,
            'vaulter' => $config,
            'vaulter-drive' => $drive,
            'vaulter-collaboration' => $collaboration,
        ]);
        foreach ([VaulterServiceProvider::class, VaulterMediaServiceProvider::class, VaulterDriveServiceProvider::class,
            VaulterDocumentsServiceProvider::class, VaulterCollaborationServiceProvider::class] as $provider) {
            $app->register($provider);
        }
        $app->booted(static function () use ($app) {
            $app->bind(HostUserResolver::class, static fn () => $app->make(OfficeAccess::class));
        });
    }
}
