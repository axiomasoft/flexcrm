<?php

declare(strict_types=1);

namespace FlexCrm\Files\Operations;

use Closure;
use FlexChassis\Kernel\Database\TransactionState;
use FlexCrm\Files\FilesHttpTenantResolver;
use Illuminate\Contracts\Encryption\Encrypter;
use Redis;
use RuntimeException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;
use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesWireReceiver;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\Selection;
use Throwable;

final readonly class FilesOwnerAdmission
{
    public function __construct(private Application $app) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (!isset(FilesOwnerCommandRegistry::ROUTES[$request->getPathInfo()])) {
            return $next($request);
        }
        $protocol = FilesWireReceiver::protocol($this->app);
        $wire = new WireRequest($request->getRealMethod(), $request->getPathInfo(), $request->headers->all(), $request->getContent());
        try {
            $call = $protocol->verifyRequest($wire, FilesOwnerCommandRegistry::operation($wire->path));
            if (!$request->isSecure() || $request->getRequestUri() !== $wire->path || $request->method() !== 'POST') {
                throw new WireError('invalid_owner_transport', 403, 'An exact internal HTTPS route is required.');
            }
            FilesOwnerCommandRegistry::validate($call);
        } catch (WireError $error) {
            return self::response(isset($call)
                ? $protocol->response($call, $protocol->failure($error, $call->traceparent))
                : $protocol->rejectRequest($wire, $error));
        }
        $request->attributes->set(self::class, [$call, $wire]);
        try {
            return $next($request);
        } finally {
            $request->attributes->remove(self::class);
        }
    }

    public function dispatch(Request $request): Response
    {
        $admitted = $request->attributes->get(self::class);
        if (!is_array($admitted) || !$request->attributes->get(CellHttpTenantAdmission::SELECTION_ATTRIBUTE) instanceof Selection) {
            return new Response('', 403);
        }
        [$call, $wire] = $admitted;
        $protocol = FilesWireReceiver::protocol($this->app);
        try {
            $scope = FilesOwnerCommandRegistry::scope($this->app, $call);
            $expiresMs = min((int) (microtime(true) * 1000) + $call->deadline->remainingMs(),
                $call->context->issuedAtUnixMs + $call->admittedBudgetMs);
            $reply = isset(FilesOwnerCommandRegistry::WORKER_ROUTES[$wire->path])
                ? $this->forward($call, $wire, $scope->binding->identityKey(), $expiresMs)
                : $this->app->make(FilesOwnerCommandRegistry::class)->execute($wire, $expiresMs);
        } catch (WireError $error) {
            $reply = $protocol->response($call, $protocol->failure($error, $call->traceparent));
        } catch (Throwable) {
            $reply = $protocol->response($call, $protocol->failure(
                new WireError('owner_unavailable', 503, 'Owner outcome requires reconciliation.', true, 1),
                $call->traceparent, WireOutcome::Unknown,
            ));
        }

        return self::response($reply);
    }

    private function forward(WireCall $call, WireRequest $wire, string $binding, int $expiresMs): WireResponse
    {
        $redis = $this->redis(false);
        $correlation = bin2hex(random_bytes(24));
        $packet = [
            'v' => 1, 'correlationId' => $correlation, 'deadline' => $expiresMs,
            'binding' => hash('sha256', $binding), 'signedRequest' => (array) $wire,
        ];
        $encrypted = $this->seal($packet);
        $ttl = min($call->deadline->remainingMs(), $expiresMs - (int) (microtime(true) * 1000));
        if ($ttl < 1 || !$redis->set('files:owner:claim:'.$correlation, hash('sha256', $encrypted), ['nx', 'px' => $ttl])
            || !$redis->xAdd(config('queue.owner.stream'), '*', ['packet' => $encrypted], config('queue.owner.max_messages'))) {
            throw new RuntimeException();
        }
        $replyKey = 'files:owner:reply:'.$correlation;
        do {
            $reply = $redis->rawCommand('GETDEL', $replyKey);
            if (is_string($reply)) {
                $packet = $this->open($reply);
                if (($packet['correlationId'] ?? null) !== $correlation || ($packet['deadline'] ?? null) !== $expiresMs
                    || ($packet['audience'] ?? null) !== 'files' || ($packet['operationId'] ?? null) !== $call->operationId
                    || ($packet['digest'] ?? null) !== $call->inputHash->value || $call->deadline->remainingMs() <= 0
                    || $expiresMs <= microtime(true) * 1000) {
                    throw new RuntimeException();
                }
                $response = $packet['response'];

                return new WireResponse($response['status'], $response['headers'], $response['body']);
            }
            usleep(3000);
        } while ($call->deadline->remainingMs() > 0 && $expiresMs > microtime(true) * 1000);

        throw new RuntimeException();
    }

    public function consume(): void
    {
        $redis = $this->redis(true);
        $stream = config('queue.owner.stream');
        $messages = $redis->xRead([$stream => '0-0'], 1, 50);
        foreach ($messages[$stream] ?? [] as $id => $entry) {
            if ($redis->xDel($stream, [$id]) !== 1) {
                continue;
            }
            $encrypted = $entry['packet'];
            $packet = $this->open($encrypted);
            $correlation = $packet['correlationId'] ?? '';
            $expiresMs = $packet['deadline'] ?? 0;
            if (($packet['v'] ?? null) !== 1 || !is_int($expiresMs) || $expiresMs <= microtime(true) * 1000
                || !is_string($correlation) || !preg_match('/\A[0-9a-f]{48}\z/D', $correlation)
                || $redis->rawCommand('GETDEL', 'files:owner:claim:'.$correlation) !== hash('sha256', $encrypted)) {
                continue;
            }
            $raw = $packet['signedRequest'];
            $wire = new WireRequest($raw['method'], $raw['path'], $raw['headers'], $raw['body']);
            if (!isset(FilesOwnerCommandRegistry::WORKER_ROUTES[$wire->path])) {
                continue;
            }
            $call = FilesWireReceiver::protocol($this->app)->verifyRequest(
                $wire, FilesOwnerCommandRegistry::operation($wire->path),
            );
            $scope = FilesOwnerCommandRegistry::scope($this->app, $call);
            $tenant = FilesHttpTenantResolver::deployedBinding($this->app);
            if (!$tenant || hash('sha256', $scope->binding->identityKey()) !== $packet['binding']
                || $expiresMs > $call->context->issuedAtUnixMs + $call->admittedBudgetMs) {
                continue;
            }
            $response = $this->app->make(TenantRuntime::class)->run(
                $tenant->toSelection(), new Purpose('files:project-fence'),
                fn () => $this->app->make(FilesOwnerCommandRegistry::class)->execute($wire, $expiresMs),
            );
            $reply = $this->seal([
                'correlationId' => $correlation, 'deadline' => $expiresMs, 'audience' => 'files',
                'operationId' => $call->operationId, 'digest' => $call->inputHash->value, 'response' => (array) $response,
            ]);
            $ttl = $expiresMs - (int) (microtime(true) * 1000);
            if ($ttl > 0 && !$redis->set('files:owner:reply:'.$correlation, $reply, ['nx', 'px' => $ttl])) {
                throw new RuntimeException();
            }
        }
    }

    private function redis(bool $worker): Redis
    {
        foreach ($this->app->make('db')->getConnections() as $db) {
            if (TransactionState::isOpen($db)) {
                throw new RuntimeException();
            }
        }
        $config = config('database.redis.files_owner');
        if (!extension_loaded('redis') || ($config['scheme'] ?? null) !== 'tls'
            || ($config['username'] ?? null) !== ($worker ? 'files_owner_worker' : 'files_owner_http')
            || empty($config['password']) || empty($config['host']) || !is_file($config['context']['stream']['cafile'] ?? '')
            || config('database.connections.pgsql.username') !== ($worker ? 'office_files_worker' : 'office_files_runtime')) {
            throw new RuntimeException();
        }

        $redis = new Redis();
        if (!$redis->connect('tls://'.$config['host'], $config['port'], $config['timeout'], null, 0,
            $config['read_timeout'], $config['context']) || !$redis->auth([$config['username'], $config['password']])) {
            throw new RuntimeException();
        }
        $redis->setOption(Redis::OPT_MAX_RETRIES, $config['max_retries']);

        return $redis;
    }

    private function seal(array $packet): string
    {
        $ciphertext = $this->app->make(Encrypter::class)->encryptString(json_encode($packet, JSON_THROW_ON_ERROR));
        if (strlen($ciphertext) > config('queue.owner.max_bytes')) {
            throw new RuntimeException();
        }

        return $ciphertext;
    }

    private function open(string $ciphertext): array
    {
        if (strlen($ciphertext) > config('queue.owner.max_bytes')) {
            throw new RuntimeException();
        }

        return json_decode($this->app->make(Encrypter::class)->decryptString($ciphertext), true, 16, JSON_THROW_ON_ERROR);
    }

    private static function response(WireResponse $response): Response
    {
        return new Response($response->body, $response->status, $response->headers + ['Cache-Control' => 'no-store']);
    }
}
