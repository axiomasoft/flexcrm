<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Webhook\Actions;

use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexCrm\Modules\Collab\Domain\Revocation\StalePermissionVersion;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\FilesRoomCredentials;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;
use Vaulter\Collaboration\CollaborationHub;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Collaboration\Exceptions\CollaborationEpochMismatchException;
use Vaulter\Documents\Exceptions\CollaborationUnavailableException;
use Vaulter\Documents\Exceptions\NotADocumentException;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;

final readonly class RecheckHubSessionsAction
{
    public function __construct(
        private FilesRoomCredentials $credentials,
        private RunFencedHubRequestAction $fence,
        private CollaborationHub $hub,
    ) {}

    /** @return list<array{id:string,access:string,reason:?string,jti:?string}> */
    public function execute(mixed $connections): array
    {
        if (!is_array($connections) || !array_is_list($connections) || $connections === [] || count($connections) > 200) {
            throw ValidationException::withMessages(['connections' => ['Expected 1 to 200 collaboration connections.']]);
        }
        $results = [];
        foreach ($connections as $entry) {
            $id = is_array($entry) ? ($entry['id'] ?? null) : null;
            $token = is_array($entry) ? ($entry['token'] ?? null) : null;
            if (!is_string($id) || $id === '' || strlen($id) > 191 || !is_string($token)) {
                throw ValidationException::withMessages(['connections' => ['Invalid collaboration connection.']]);
            }
            $results[] = $this->recheck($id, $token);
        }

        return $results;
    }

    /** @return array{id:string,access:string,reason:?string,jti:?string} */
    private function recheck(string $id, string $token): array
    {
        $jti = null;
        try {
            $room = $this->credentials->verify($token);
            $call = $room->call;
            $jti = $call->jti;
            $opened = $this->fence->execute($room, false, fn () => $this->hub->authenticate($call, $call->room));
            if ($opened?->ability !== null) {
                return ['id' => $id, 'access' => $opened->writable ? 'write' : 'read', 'reason' => null, 'jti' => $jti];
            }
            $reason = 'revoked';
        } catch (StalePermissionVersion|HttpResponseException|PermissionDeniedException|TenantBindingMismatchException|AccessDeniedHttpException) {
            $reason = 'revoked';
        } catch (AuthenticationException) {
            $reason = 'token';
        } catch (CollaborationEpochMismatchException) {
            $reason = 'generation';
        } catch (CollaborationUnavailableException) {
            $reason = 'unavailable';
        } catch (NodeNotFoundException|NotADocumentException) {
            $reason = 'gone';
        }

        return ['id' => $id, 'access' => 'none', 'reason' => $reason, 'jti' => $jti];
    }
}
