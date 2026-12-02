<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\AttachmentRepository;
use FlexCrm\Modules\Messenger\Application\Ports\ContentAddressedStorage;
use FlexCrm\Modules\Messenger\Application\Ports\MalwareScanner;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Ports\UploadSessions;
use FlexCrm\Modules\Messenger\Application\Ports\VoiceWaveforms;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Application\Ports\VaulterMediaAuthority;
use FlexCrm\Modules\Messenger\Domain\AttachmentUpload;
use FlexCrm\Modules\Messenger\Domain\VaulterPointer;
use Throwable;

final readonly class MessengerAttachments
{
    public function __construct(
        private MessengerTransaction $transactions,
        private ChannelPolicy $policy,
        private AttachmentRepository $attachments,
        private UploadSessions $sessions,
        private ContentAddressedStorage $storage,
        private MalwareScanner $scanner,
        private VaulterMediaAuthority $custody,
        private VoiceWaveforms $waveforms,
    ) {}

    public function upload(MessengerAccess $access, AttachmentUpload $upload): string
    {
        $access->require('comms.messenger.enabled');
        if ($upload->voice) {
            $access->require('comms.voice_messages.enabled');
        }
        $file = $upload->inspect();
        $id = $upload->operationId;
        $claim = $this->transactions->run($access->scope, function () use ($access, $upload, $file): array {
            $channel = $this->policy->authorize($access, $upload->channelId, write: true);

            return $this->attachments->claim($upload, $access->actorId, $channel['company_id'], $file);
        });

        if ($claim['state'] === 'quarantined') {
            $this->custody->quarantine($access, $id, $claim['pointer']);
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.attachment_quarantined', 'Attachment is quarantined.');
        }

        $lease = $claim['lease'];
        if ($lease !== null) {
            try {
                $session = $this->sessions->create($access, $upload, $file);
                $key = $session->pointer->objectKey($access->scope->accountId);
                $created = $this->storage->put($session, $key, $upload->path, $file['size']);
                $scan = $this->scanner->scan($upload->path);

                if ($scan['clean']) {
                    if (!$created && ($session->priorCleanDefinitions === null || $session->priorCleanDefinitions === '')) {
                        throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.cas_object_scan_unverified', 'CAS object malware scan unverified.');
                    }

                    $this->custody->acceptClean($access, $id, $session->pointer->value(), $scan['definitions']);
                }

                $this->transactions->run($access->scope, function () use ($access, $upload, $lease, $session, $scan): void {
                    if ($scan['clean']) {
                        $this->policy->authorize($access, $upload->channelId, write: true);
                    }
                    $this->attachments->finish($upload->operationId, $lease, $session->pointer, $scan['definitions'], $scan['clean']);
                });
            } catch (Throwable $failure) {
                try {
                    $this->transactions->run($access->scope, fn () => $this->attachments->markUncertain($id, $lease));
                } catch (Throwable $secondaryFailure) {
                    report($secondaryFailure);
                }
                throw $failure;
            }

            if (!$scan['clean']) {
                $this->custody->quarantine($access, $id, $session->pointer->value());
                throw new DomainProblem(ProblemCategory::Validation, 'messenger.attachment_quarantined', 'Attachment failed malware scan.');
            }
        }

        if ($upload->voice) {
            $this->waveforms->enqueue($access->scope, $id);
        }

        return $id;
    }

    public function authorizeDownload(MessengerAccess $access, string $id): VaulterPointer
    {
        $access->require('comms.messenger.enabled');
        $attachment = $this->transactions->run($access->scope, function () use ($access, $id): array {
            $attachment = $this->attachments->cleanAttachment($id);
            if ($attachment === null) {
                throw new DomainProblem(ProblemCategory::Authorization, 'messenger.attachment_access_denied', 'Attachment access denied.');
            }
            $this->policy->authorize($access, $attachment['channel_id']);

            return $attachment;
        });
        $pointer = VaulterPointer::parse($attachment['pointer']);
        $this->custody->authorizeDownload($access, $pointer->value());

        $this->transactions->run($access->scope, function () use ($access, $attachment, $id): void {
            if ($this->attachments->cleanAttachment($id) !== $attachment) {
                throw new DomainProblem(ProblemCategory::Authorization, 'messenger.attachment_access_denied', 'Attachment access denied.');
            }
            $this->policy->authorize($access, $attachment['channel_id']);
        });

        return $pointer;
    }
}
