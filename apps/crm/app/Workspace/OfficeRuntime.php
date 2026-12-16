<?php

declare(strict_types=1);

namespace App\Workspace;

use Composer\Autoload\ClassLoader;
use FlexCrm\Modules\Collab\Infrastructure\Workspace\CompanyProfile;
use FlexCrm\Modules\Collab\Infrastructure\Workspace\CompanyTenant;
use FlexCrm\Modules\Collab\Infrastructure\Workspace\OfficeAccess;
use Illuminate\Foundation\Application;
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

    /** Local HTTP only. Keep the Files package graph out of other CRM requests and commands. */
    public static function register(Application $app): void
    {
        if (! $app->environment('local') || ! getenv('DEV_WORKSPACE_DB_PASSWORD') || $app->runningInConsole()) {
            return;
        }
        $path = $app->make(Request::class)->getPathInfo();
        if (! str_starts_with($path, self::HUB) && ! in_array($path, [
            '/api/v1/ui/workspace/document', '/api/v1/ui/workspace/document-rename',
            '/api/v1/ui/workspace/document-session', '/api/v1/ui/workspace/folder',
        ], true)) {
            return;
        }
        $root = dirname(__DIR__, 4);
        $files = $root.'/apps/files';
        $loader = new ClassLoader;
        foreach (require $files.'/vendor/composer/autoload_psr4.php' as $prefix => $dirs) {
            // App classes keep precedence. Only dependencies missing from CRM fall back to Files.
            $loader->addPsr4($prefix, $dirs);
        }
        $loader->addPsr4('FlexCrm\\Modules\\Collab\\', $root.'/modules/files/Collab/src');
        $loader->register();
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
            'jwt_keys' => ['workspace' => hash_hmac('sha256', 'workspace:vaulter:room', $app['config']['app.key'])],
            'jwt_active_kid' => 'workspace',
            'webhook_secret' => trim(file_get_contents('/key/webhook')),
            'token_ttl' => 40,
            'clock_skew' => 3,
        ] + $collaboration['hub'];
        $app['config']->set([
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
