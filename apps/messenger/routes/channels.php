<?php

declare(strict_types=1);

use FlexCrm\Messenger\MessengerAdmissionProof;
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\EnsureEntityChannelHandler;
use FlexCrm\Modules\Messenger\Application\Pipeline\ValidateTariffEntitlementStage;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Services\ChannelPolicy;
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions\CrmEntityChannelPolicy;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityChannel;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Notifications\Application\Ports\ChannelVersions;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeChannelAccess;
use FlexCrm\Modules\Notifications\Domain\RealtimePrincipal;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeChannelResources;
use FlexCrm\Modules\Notifications\Presentation\Http\RealtimeAuthController;
use FlexCrm\Modules\Notifications\Presentation\Http\RealtimePrincipalResolver;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

return static function (Application $app, Router $router): void {
    $app->bindIf(RealtimePrincipalResolver::class, static fn (Application $app) => new class($app) implements RealtimePrincipalResolver {
        public function __construct(private readonly Application $app) {}

        public function resolve(Request $request): ?RealtimePrincipal
        {
            $access = $request->attributes->get(MessengerAccess::class);
            if (!$access instanceof MessengerAccess) {
                return null;
            }
            $admission = $request->attributes->get(RealtimePrincipal::class);
            if ($admission instanceof RealtimePrincipal && $admission->scope === $access->scope) {
                if ($this->app->bound(MessengerAdmissionProof::class)) {
                    $this->app->make(ValidateTariffEntitlementStage::class)
                        ->requireFeature($access->scope->accountId, ValidateTariffEntitlementStage::MESSENGER);

                    return $this->app->make(MessengerTransaction::class)->run($access->scope, static fn (): RealtimePrincipal => $admission);
                }

                return $admission;
            }

            $user = $request->user();
            if ($user === null || (string) $user->getAuthIdentifier() !== $access->actorId) {
                return null;
            }
            $token = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
            if ($token instanceof \Illuminate\Database\Eloquent\Model && $token->getKey() !== null) {
                $session = 'token:'.$token->getKey();
            } elseif ($request->hasSession() && $request->session()->isStarted()) {
                $session = 'session:'.$request->session()->getId();
            } else {
                return null;
            }

            return new RealtimePrincipal($access->scope, hash('sha256', $session));
        }
    });
    $app->bindIf(RealtimeChannelAccess::class, static fn (Application $app) => new class($app) implements RealtimeChannelAccess {
        public function __construct(private readonly Application $app) {}

        public function allows(RealtimePrincipal $principal, array $channel): bool
        {
            $access = $this->app->make('request')->attributes->get(MessengerAccess::class);
            if (!$access instanceof MessengerAccess || $access->scope !== $principal->scope
                || $channel['account'] !== $principal->accountHex) {
                return false;
            }
            if ($channel['type'] === 'user') {
                return $channel['id'] === $access->actorId;
            }

            $tx = $this->app->make(MessengerTransaction::class);
            if ($channel['type'] === 'ent') {
                $access->require('comms.messenger.enabled');
                if ($channel['version'] === null) {
                    return false;
                }
                $coordinates = $tx->run($access->scope, fn () => $this->app->make(RealtimeChannelResources::class)
                    ->entity($access->companyId, $channel['id'], $channel['version']));
                if ($coordinates === null) {
                    return false;
                }
                $entity = new EntityReference($coordinates['entity_type'], $coordinates['entity_id']);
                $this->app->make(EnsureEntityChannelHandler::class)->authorizeSubject($access, $entity,
                    new EntityChannel($channel['id'], $channel['version'], 'active'), null,
                    workspaceCompany: $entity->type === 'company' && $entity->id === $access->companyId);

                return $tx->run($access->scope, fn () => $this->app->make(EnsureEntityChannelHandler::class)
                    ->authorizedChannel($access, $entity, $channel['version'])->channelId) === $channel['id'];
            }

            if ($channel['type'] === 'msg') {
                return $this->app->make(ChannelPolicy::class)->withChannel($access, $channel['id'],
                    static fn (array $row): bool => (int) $row['acl_version'] === $channel['version']);
            }

            return $tx->run($access->scope, fn () => match ($channel['type']) {
                'omni' => in_array('comms.omnichannel.read', $access->capabilities, true)
                    && $this->app->make(ChannelVersions::class)->current('omni', $channel['id']) === $channel['version'],
                'company', 'dept', 'group' => $this->app->make(RealtimeChannelResources::class)->member($channel['type'], $channel['id']),
                default => false,
            });
        }
    });

    if ($app->routesAreCached()) {
        return;
    }
    foreach (['/broadcasting/user-auth', '/api/v1/realtime/user-auth'] as $path) {
        $router->post($path, [RealtimeAuthController::class, 'user'])->middleware('api');
    }
    foreach (['/broadcasting/auth', '/api/v1/realtime/auth'] as $path) {
        $router->post($path, [RealtimeAuthController::class, 'channel'])->middleware('api');
    }
    $router->post('/api/v1/comms/sync/bootstrap', static function (Request $request, RealtimePrincipalResolver $principals,
        RealtimeChannelResources $resources, MessengerTransaction $tx, ChannelVersions $versions) {
        $principal = $principals->resolve($request) ?? abort(403);
        $access = $request->attributes->get(MessengerAccess::class);
        abort_unless($access instanceof MessengerAccess && $access->scope === $principal->scope, 403);
        $requested = $request->input('channels');
        if (!is_array($requested) || count($requested) > 20 || ($requested !== [] && array_is_list($requested))) {
            abort(422);
        }
        $result = [];
        foreach ($requested as $rawId => $state) {
            $id = (string) $rawId;
            $version = is_array($state) ? $state['acl_version'] ?? null : null;
            $after = is_array($state) ? $state['after_message_id'] ?? null : null;
            $revision = is_array($state) ? $state['since_revision'] ?? 0 : null;
            try {
                NotificationInput::uuid($id);
                if ($after !== null) {
                    NotificationInput::uuid($after);
                }
            } catch (InvalidArgumentException) {
                abort(422);
            }
            if (!is_int($version) || $version < 1 || !is_int($revision) || $revision < 0) {
                abort(422);
            }

            $result[$id] = ['status' => 'revoked'];
            foreach (['msg', 'ent', 'omni'] as $space) {
                try {
                    if ($space === 'msg') {
                        $result[$id] = app(ChannelPolicy::class)->withChannel($access, $id, static function (array $row) use (
                            $resources, $versions, $id, $version, $after, $revision,
                        ): array {
                            $live = $versions->current('msg', $id, lock: true);
                            if ($live === null || ($row['project_id'] !== null && ($live !== $version || $live !== $row['acl_version']))) {
                                return ['status' => 'revoked'];
                            }
                            $items = $after === null && $revision > 0 ? null : $resources->delta('msg', $id, $after);

                            return $items === null
                                ? ['status' => 'gap_repair_required']
                                : ['status' => 'delta', 'acl_version' => $live, 'messages' => $items];
                        });
                        break;
                    }
                    $entity = null;
                    $entityVersion = null;
                    if ($space === 'ent') {
                        // CRM authorization may perform network I/O. Recheck its ACL version under the final lock.
                        $candidate = $tx->run($principal->scope, static function () use ($access, $versions, $resources, $id): ?array {
                            $current = $versions->current('ent', $id);
                            $coordinates = $current === null ? null : $resources->entity($access->companyId, $id, $current);

                            return $coordinates === null ? null : [
                                new EntityReference($coordinates['entity_type'], $coordinates['entity_id']), $current,
                            ];
                        });
                        if ($candidate === null) {
                            continue;
                        }
                        [$entity, $entityVersion] = $candidate;
                        $access->require('comms.messenger.enabled');
                        app(CrmEntityChannelPolicy::class)->authorize($access, $entity, new EntityChannel($id, $entityVersion, 'active'), null);
                    }
                    $response = $tx->run($principal->scope, static function () use (
                        $access, $versions, $resources, $space, $id, $entity, $entityVersion, $after, $revision,
                    ): ?array {
                        $liveVersion = $versions->current($space, $id, lock: true);
                        if ($liveVersion === null) {
                            return null;
                        }
                        if ($entity !== null) {
                            if ($entityVersion !== $liveVersion
                                || app(EnsureEntityChannelHandler::class)->authorizedChannel($access, $entity, $liveVersion)->channelId !== $id) {
                                return null;
                            }
                        } else {
                            $access->require('comms.omnichannel.read');
                        }

                        $items = $after === null && $revision > 0 ? null : $resources->delta($space, $id, $after);

                        return $items === null
                            ? ['status' => 'gap_repair_required']
                            : ['status' => 'delta', 'acl_version' => $liveVersion, 'messages' => $items];
                    });
                    if ($response !== null) {
                        $result[$id] = $response;
                        break;
                    }
                } catch (DomainProblem $problem) {
                    if ($space === 'msg' && $problem->errorCode === 'messenger.project_scope_unavailable') {
                        break;
                    }
                    if (!in_array($problem->httpStatus(), [403, 404, 409], true)) {
                        throw $problem;
                    }
                }
            }
        }

        return response()->json(['channels' => $result], headers: ['Cache-Control' => 'no-store']);
    })->middleware('api');
};
