<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Vaulter;

use FlexCrm\Files\FilesHttpTenantResolver;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Tenant\Data\Context\Selection;
use Throwable;
use Vaulter\Collaboration\CollaborationCallResolver;
use Vaulter\Collaboration\Http\Support\HubProtocol;

final readonly class HubTenantSelection
{
    private const array HUB_TOKEN_PATHS = [
        '/api/vaulter/v1/collaboration/hub/authenticate',
        '/api/vaulter/v1/collaboration/hub/load',
        '/api/vaulter/v1/collaboration/hub/renew',
        '/api/vaulter/v1/collaboration/hub/append',
    ];

    private const array HUB_ONLY_PATHS = [
        '/api/vaulter/v1/collaboration/hub/compaction/lease',
        '/api/vaulter/v1/collaboration/hub/checkpoint',
        '/api/vaulter/v1/collaboration/hub/ownership/acquire',
        '/api/vaulter/v1/collaboration/hub/ownership/renew',
        '/api/vaulter/v1/collaboration/hub/commands/settle',
    ];

    private const string HUB_COMMANDS_NEXT_PATH = '/api/vaulter/v1/collaboration/hub/commands/next';
    private const string HUB_RECHECK_PATH = '/api/vaulter/v1/collaboration/hub/recheck';

    public function __construct(private Application $app) {}

    public function resolve(Request $request): ?Selection
    {
        $path = $request->getPathInfo();
        $isToken = in_array($path, self::HUB_TOKEN_PATHS, true);
        $isHubOnly = in_array($path, self::HUB_ONLY_PATHS, true);
        $isCommandsNext = $path === self::HUB_COMMANDS_NEXT_PATH;
        $isRecheck = $path === self::HUB_RECHECK_PATH;
        if ((!$isToken && !$isHubOnly && !$isCommandsNext && !$isRecheck)
            || !$request->isMethod('POST')
            || $request->query->count() !== 0
            || $request->getRequestUri() !== $path) {
            return null;
        }

        try {
            HubProtocol::require($request);
            $rawBody = $request->getContent();
            $ts = $request->header(CollaborationCallResolver::TIMESTAMP_HEADER);
            $sig = $request->header(CollaborationCallResolver::SIGNATURE_HEADER);

            $cache = $this->app->make('cache');
            $previousDriver = $cache->getDefaultDriver();
            try {
                $cache->setDefaultDriver('central');
                if (!$this->app->make(CollaborationCallResolver::class)->verifyHub($ts, $sig, $rawBody)) {
                    return null;
                }
            } finally {
                $cache->setDefaultDriver($previousDriver);
            }

            $request->attributes->set(
                HubCollaborationAdmission::PREVERIFIED_HMAC_ATTR,
                hash('sha256', ($ts ?? '')."\n".($sig ?? '')."\n".$rawBody),
            );

            $deployed = FilesHttpTenantResolver::deployedBinding($this->app);
            if ($deployed === null) {
                return null;
            }

            $matchesDeployed = static fn (FilesRoomCredential $room): bool => $room->scope->binding !== null
                && $room->scope->accountId === $deployed->accountId
                && $room->scope->incarnation === $deployed->incarnation
                && $room->scope->binding->resourceRef === $deployed->resourceRef
                && $room->scope->binding->recoveryGeneration === $deployed->recoveryGeneration;

            $decoded = $rawBody === '' ? [] : json_decode($rawBody, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                return null;
            }

            $credentials = $this->app->make(FilesRoomCredentials::class);
            $bearer = $request->bearerToken();
            $needsToken = $isToken
                || (($isCommandsNext || $isHubOnly) && is_string($bearer) && $bearer !== '');

            if ($needsToken) {
                if (!$matchesDeployed($credentials->verify($bearer))) {
                    return null;
                }
            } elseif ($isRecheck) {
                $connections = $decoded['connections'] ?? null;
                if (!is_array($connections) || !array_is_list($connections) || $connections === [] || count($connections) > 200) {
                    return null;
                }
                foreach ($connections as $entry) {
                    $token = is_array($entry) ? ($entry['token'] ?? null) : null;
                    if (!is_string($token) || $token === '') {
                        continue;
                    }
                    try {
                        $room = $credentials->verify($token);
                    } catch (AuthenticationException) {
                        continue;
                    }
                    if (!$matchesDeployed($room)) {
                        return null;
                    }
                }
            }

            return $deployed->toSelection();
        } catch (Throwable) {
            return null;
        }
    }
}
