<?php

declare(strict_types=1);

namespace App\Workspace;

use App\Tenancy\SpaAssertionHttpAdmission;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\Selection;
use Vaulter\Collaboration\CollaborationCallResolver;
use Vaulter\Collaboration\Http\Middleware\ResolveCollaborationCall;
use Vaulter\Collaboration\Http\Support\HubProtocol;

/** Local hub callbacks have no browser session. Keep routing hints in Central, never a SPA credential. */
final class HubAdmission
{
    private const QUEUE = 'workspace:collab:pending';

    /** @param array<string, mixed> $session */
    public static function remember(Request $request, array $session, string $node): void
    {
        $binding = $request->attributes->get('workspace.room.context') + ['node' => $node];
        $cache = Cache::store('central');
        if (isset($session['token'])) {
            $cache->put('workspace:room:'.hash('sha256', $session['token']), $binding, 60);
        }
        // A hint only. Vaulter owns the durable journal, leases and compare-and-swap checkpoints.
        if (! isset($session['jti']) && ($session['mode'] ?? 'write') === 'write') {
            // Keep each editor's routing hint separate even if another editor subsequently loses access.
            $hint = $node.':'.$binding['sub'];
            $cache->put('workspace:pending:'.$hint, $binding, 3600);
            // Strict rooms become eligible after 60s idle or 200 updates.
            $queue = Redis::connection('redis-central');
            $queue->zadd(self::QUEUE, time() + 62, $hint);
            if (isset($session['seq']) && $session['seq'] % 200 === 0) {
                $queue->zadd(self::QUEUE, time(), 'batch:'.$hint);
            }
        }
    }

    public function handle(Request $request, Closure $next): Response
    {
        $operation = substr($request->getPathInfo(), strlen(OfficeRuntime::HUB));
        abort_unless($request->isMethod('POST') && $request->query->count() === 0, 404);
        HubProtocol::require($request);
        $resolver = app(CollaborationCallResolver::class);
        // The replay nonce belongs to the hub, before a tenant can be selected.
        $default = Cache::getDefaultDriver();
        try {
            Cache::setDefaultDriver('central');
            abort_unless($resolver->verifyHub($request->header(CollaborationCallResolver::TIMESTAMP_HEADER),
                $request->header(CollaborationCallResolver::SIGNATURE_HEADER), $request->getContent()), 401);
        } finally {
            Cache::setDefaultDriver($default);
        }

        $cache = Cache::store('central');
        if (str_starts_with($operation, 'commands/') || str_starts_with($operation, 'ownership/')) {
            if ($operation === 'commands/next' && ! $request->has('document_id')) {
                // Local CRM has no offline command producers. Active rooms poll under their own fence.
                return HubProtocol::mark(new JsonResponse(['targets' => []]));
            }
            $binding = $cache->get('workspace:journal:'.$request->input('document_id'));
            abort_unless(is_array($binding) && isset($binding['node']), 403);
        } elseif ($operation === 'compaction/lease') {
            $queue = Redis::connection('redis-central');
            $due = $queue->zrangebyscore(self::QUEUE, '-inf', (string) time(), ['limit' => [0, 1]])[0] ?? null;
            if ($due === null) {
                return HubProtocol::mark(new JsonResponse([]));
            }
            $queue->command('zrem', [self::QUEUE, $due]);
            $hint = str_starts_with($due, 'batch:') ? substr($due, 6) : $due;
            $binding = $cache->get('workspace:pending:'.$hint);
            if (! is_array($binding) || ! isset($binding['node'])) {
                return HubProtocol::mark(new JsonResponse([]));
            }
        } elseif ($operation === 'checkpoint') {
            $binding = $cache->get('workspace:lease:'.hash('sha256', (string) $request->input('lease_token')));
            abort_unless(is_array($binding) && isset($binding['node']) && $binding['node'] === $request->input('document'), 403);
        } else {
            $token = $operation === 'recheck' ? $request->input('connections.0.token') : $request->bearerToken();
            $call = $resolver->verifyToken($token);
            abort_unless($call !== null, 401);
            $binding = $cache->get('workspace:room:'.hash('sha256', $token));
            abort_unless(is_array($binding) && isset($binding['company'], $binding['sub'], $binding['node'])
                && $call->tenant === $binding['company'] && $call->principal->id === $binding['sub']
                && $call->ref->nodeId === $binding['node'], 403);
            if ($operation === 'recheck') {
                foreach ($request->input('connections') as $connection) {
                    abort_unless($cache->get('workspace:room:'.hash('sha256', $connection['token'])) === $binding, 403);
                }
            } else {
                abort_unless($request->input('room') === $call->room, 403);
            }
            $request->attributes->set(ResolveCollaborationCall::ATTRIBUTE, $call);
        }
        $request->attributes->set('workspace.hub.node', $binding['node']);
        $request->attributes->set(Selection::class, app(SpaAssertionHttpAdmission::class)->admitRoom($request, $binding));
        $response = $next($request);
        if ($response instanceof JsonResponse && $response->isSuccessful()) {
            $data = $response->getData(true);
            if ($operation === 'load' && isset($data['document_id'])) {
                $cache->put('workspace:journal:'.$data['document_id'], $binding + ['document' => $data['document_id']], 3600);
                $cache->put('workspace:node:'.$binding['node'], $data['document_id'], 3600);
            } elseif ($operation === 'compaction/lease') {
                foreach ($data as $lease) {
                    $cache->put('workspace:lease:'.hash('sha256', $lease['lease_token']),
                        ['node' => $lease['document']] + $binding, 120);
                }
            } elseif (in_array($operation, ['append', 'renew', 'commands/settle'], true)) {
                $document = $cache->get('workspace:node:'.$binding['node']);
                if (is_string($document) && $document !== '') {
                    $cache->put('workspace:journal:'.$document, $binding + ['document' => $document], 3600);
                    $cache->put('workspace:node:'.$binding['node'], $document, 3600);
                }
                self::remember($request, $data, $binding['node']);
            }
        }
        // A permission change may have retired this hint. The journal and other editors' hints remain.
        if ($operation === 'compaction/lease' && in_array($response->getStatusCode(), [403, 404], true)) {
            return HubProtocol::mark(new JsonResponse([]));
        }

        return $response;
    }
}
