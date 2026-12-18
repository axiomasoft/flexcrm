<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Http;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Contracts\BlobReader;
use FlexCrm\Modules\DocumentVault\Contracts\VaultBlob;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Exceptions\Context\ContextDenied;

/** Internal, empty response carrying only the authorized immutable object description. */
final class DetachedVaultDownload extends Response
{
    private readonly int $requestIdentity;
    private readonly int $principalIdentity;
    private readonly string $company;
    private readonly ?string $actor;
    private readonly ?string $role;
    private readonly ?string $range;

    public function __construct(
        Request $request,
        FilesDrivePrincipal $principal,
        private readonly string $node,
        private readonly VaultBlob $blob,
        private readonly ?string $revision = null,
    ) {
        if (!$this->matches($request, $principal) || $principal->scope->scopeId !== $blob->company) {
            throw new ContextDenied();
        }
        $this->requestIdentity = spl_object_id($request);
        $this->principalIdentity = spl_object_id($principal);
        $this->company = $blob->company;
        $this->actor = $principal->scope->actorId;
        $this->role = $principal->scope->activeRoleId;
        $this->range = $request->headers->get('Range');
        parent::__construct('', 200, ['Cache-Control' => 'private, no-store']);
    }

    private function matches(Request $request, FilesDrivePrincipal $principal): bool
    {
        if ($request->route('node') !== $this->node || $request->route('revision') !== $this->revision
            || count($request->headers->all('Range')) > 1) {
            return false;
        }

        return $this->revision === null
            ? $principal->mayDownloadCurrentNode($this->node)
            : $principal->mayDownloadRevision($this->node, $this->revision);
    }

    public function detach(Request $request, FilesDrivePrincipal $principal, BlobReader $reader): Response
    {
        if ($this->requestIdentity !== spl_object_id($request) || $this->principalIdentity !== spl_object_id($principal)
            || $this->company !== $principal->scope->scopeId || $this->actor !== $principal->scope->actorId
            || $this->role !== $principal->scope->activeRoleId || $this->range !== $request->headers->get('Range')
            || !$this->matches($request, $principal)) {
            throw new ContextDenied();
        }
        $blob = $this->blob;

        return EncryptedStreamResponse::make($this->range, $blob->size, static fn () => $reader->open($blob));
    }
}
