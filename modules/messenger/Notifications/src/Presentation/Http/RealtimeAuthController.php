<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Presentation\Http;

use FlexCrm\Modules\Notifications\Application\Ports\RealtimeChannelAccess;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use FlexCrm\Modules\Notifications\Domain\RealtimeUserKey;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\ReverbCredentials;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final readonly class RealtimeAuthController
{
    public function __construct(
        private RealtimePrincipalResolver $principals,
        private RealtimeSessions $sessions,
        private RealtimeChannelNames $names,
        private RealtimeChannelAccess $access,
        private ReverbCredentials $credentials,
    ) {}

    public function user(Request $request): JsonResponse
    {
        $principal = $this->principals->resolve($request);
        $socket = $request->input('socket_id');
        if ($principal === null || !RealtimeUserKey::validSocket($socket)) {
            return $this->denied();
        }
        try {
            [$key, $secret] = $this->credentials->read();
            $userData = json_encode([
                'id' => $principal->userKey,
                'account_hex' => $principal->accountHex,
                'session_epoch' => $this->sessions->epoch($principal->userKey),
                'expires_at' => time() + 30,
            ], JSON_THROW_ON_ERROR);
        } catch (Throwable $error) {
            report($error);

            return $this->denied();
        }

        return $this->signed($key, $secret, $socket.'::user::'.$userData, ['user_data' => $userData]);
    }

    public function channel(Request $request): JsonResponse
    {
        $principal = $this->principals->resolve($request);
        $socket = $request->input('socket_id');
        $name = $request->input('channel_name');
        $channel = is_string($name) && strlen($name) <= 164 ? $this->names->parse($name) : null;
        if ($principal === null || !RealtimeUserKey::validSocket($socket) || $channel === null || $channel['account'] !== $principal->accountHex) {
            return $this->denied();
        }
        try {
            $epoch = $this->sessions->epoch($principal->userKey);
            if (!$this->sessions->matches($socket, $principal->userKey, $epoch)) {
                return $this->denied('realtime_user_signin_required');
            }
            if (!$this->access->allows($principal, $channel) || !$this->sessions->matches($socket, $principal->userKey, $epoch)) {
                return $this->denied();
            }
            [$key, $secret] = $this->credentials->read();
        } catch (Throwable $error) {
            report($error);

            return $this->denied();
        }

        $data = $channel['presence'] ? ['channel_data' => json_encode(['user_id' => $principal->scope->actorId], JSON_THROW_ON_ERROR)] : [];

        return $this->signed($key, $secret, $socket.':'.$name.($data === [] ? '' : ':'.$data['channel_data']), $data);
    }

    private function denied(string $code = 'realtime_channel_denied'): JsonResponse
    {
        return new JsonResponse(['code' => $code], 403, ['Cache-Control' => 'no-store']);
    }

    private function signed(string $key, string $secret, string $input, array $data): JsonResponse
    {
        return new JsonResponse(['auth' => $key.':'.hash_hmac('sha256', $input, $secret)] + $data, 200, ['Cache-Control' => 'no-store']);
    }
}
