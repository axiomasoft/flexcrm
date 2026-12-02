<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Media;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\Messenger\Application\Ports\VaulterMediaAuthority;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Domain\VaulterPointer;
use Illuminate\Support\Str;

final readonly class WireVaulterMediaAuthority implements VaulterMediaAuthority
{
    public function __construct(private MessengerWireClient $wire, private S3VoiceReader $voice) {}

    public function acceptClean(MessengerAccess $access, string $operationId, string $pointer, string $definitions): void
    {
        $this->bindPointer($access, $operationId, $pointer, 'clean', $definitions);
    }

    public function quarantine(MessengerAccess $access, string $operationId, string $pointer): void
    {
        $this->bindPointer($access, $operationId, $pointer, 'quarantined', null);
    }

    public function authorizeDownload(MessengerAccess $access, string $pointer): void
    {
        $media = VaulterPointer::parse($pointer);
        $operation = new WireOperation('files.acl.evaluate_batch', 'POST', '/internal/v1/files/acl/evaluate-batch', mutation: false);
        $result = $this->wire->call($access, 'files', $operation, (string) Str::uuid7(), null, [
            'node_ids' => [$media->nodeId],
            'ability' => 'download',
            'pointer' => $pointer,
        ]);
        if ($result->outcome === WireOutcome::NotApplied && in_array($result->status, [403, 404], true)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.attachment_access_denied', 'Attachment access denied.', legacyCode: 'attachment_access_denied');
        }

        $allowed = $result->data->allowed_ids ?? null;
        if ($result->outcome !== WireOutcome::Applied || $result->status !== 200 || !is_array($allowed)) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.media_authority_unavailable', 'Vaulter media authority is unavailable.', legacyCode: 'vaulter_media_authority_unavailable');
        }
        // A node-level ACL decision must also prove the requested immutable revision is clean.
        if (!in_array($media->nodeId, $allowed, true)
            || ($result->data->pointer ?? null) !== $pointer
            || ($result->data->scan_status ?? null) !== 'clean') {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.attachment_access_denied', 'Attachment access denied.', legacyCode: 'attachment_access_denied');
        }
    }

    public function openVoice(ScopeContext $workerScope, string $pointer): mixed
    {
        if (!$workerScope->scopeMode->isSystem() || !$workerScope->verifyBinding || $workerScope->binding === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.attachment_access_denied', 'Attachment access denied.', legacyCode: 'attachment_access_denied');
        }

        return $this->voice->open(VaulterPointer::parse($pointer)->objectKey($workerScope->accountId));
    }

    private function bindPointer(
        MessengerAccess $access,
        string $operationId,
        string $pointer,
        string $status,
        ?string $definitions,
    ): void {
        $operation = new WireOperation('files.blobs.bind_pointer', 'POST', '/internal/v1/files/blobs/bind-pointer');
        $result = $this->wire->call($access, 'files', $operation, $operationId, $operationId, [
            'pointer' => $pointer,
            'scan_status' => $status,
            'scan_definitions' => $definitions,
        ]);
        if ($result->outcome !== WireOutcome::Applied || $result->status !== 200
            || ($result->data->pointer ?? null) !== $pointer || ($result->data->scan_status ?? null) !== $status) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.media_authority_unavailable', 'Vaulter media authority is unavailable.', legacyCode: 'vaulter_media_authority_unavailable');
        }
    }
}
