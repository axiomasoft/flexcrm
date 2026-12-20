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
use Closure;
use FlexCrm\Modules\Messenger\Application\Ports\ChatGateway;
use FlexCrm\Modules\Messenger\Infrastructure\Wire\{ResolveFilesPointerClient, RetainRevisionClient};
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
        private ?ResolveFilesPointerClient $files = null,
        private ?RetainRevisionClient $retention = null,
        private ?ChatGateway $chat = null,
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

    /** Each invocation of the gate reauthorizes the target and supplies a fresh, locked owner transaction. */
    public function bindReference(MessengerAccess $access, string $message, array $input, Closure $gate, bool $entity): string
    {
        $access->require('comms.messenger.enabled');
        $access->require('messenger.channel.read');
        $access->require('messenger.message.attach');
        $access->require('messenger.message.post_internal');
        $operation = $input['operationId'];
        [$binding, $lease, $epoch] = $gate(function (string $channel, int $epoch) use ($access, $message, $input, $entity, $operation): array {
            $binding = [
                'actor_id' => $access->actorId, 'binding_role_id' => $access->scope->activeRoleId, 'company_id' => $access->companyId,
                'channel_id' => $entity ? null : $channel, 'entity_channel_id' => $entity ? $channel : null,
                'message_id' => $message, 'node_id' => $input['nodeId'], 'link_mode' => $input['mode'],
                'revision_id' => $input['revisionId'] ?? null,
            ];

            return [$binding, $this->attachments->claimReference($operation, $binding), $epoch];
        });
        try {
            $files = $this->files ?? throw ResolveFilesPointerClient::denied();
            $receipt = $files->resolve($access, $operation, $binding);
            if ($lease !== null && $binding['link_mode'] === 'pin') {
                $retention = $this->retention ?? throw ResolveFilesPointerClient::denied();
                $retained = $retention->retain($access, $operation, $binding);
                $receipt = $files->resolve($access, $operation, $binding + ['revision_kind' => $receipt['revisionKind']]);
                $receipt['receiptRef'] = $retained;
            }
            $gate(function (string $channel, int $current) use ($epoch, $operation, $binding, $lease, $receipt): void {
                if ($channel !== ($binding['channel_id'] ?? $binding['entity_channel_id']) || $epoch !== $current) {
                    throw ResolveFilesPointerClient::denied();
                }
                if ($lease !== null) {
                    $this->attachments->finishReference($operation, $binding, $lease, $receipt);
                }
                if ($this->attachments->reference($operation, $binding['entity_channel_id'], $binding['message_id']) === null) {
                    throw ResolveFilesPointerClient::denied();
                }
            });
        } catch (Throwable $failure) {
            if ($lease !== null) {
                try {
                    $gate(function (string $channel) use ($operation, $lease, $binding): void {
                        if ($channel === ($binding['channel_id'] ?? $binding['entity_channel_id'])) {
                            $this->attachments->markUncertain($operation, $lease, $binding['entity_channel_id']);
                        }
                    });
                } catch (Throwable) {
                    // Revoked access leaves the fenced lease for expiry.
                }
            }
            throw $failure;
        }

        return $operation;
    }

    public function bindChannel(MessengerAccess $access, string $channel, string $message, array $input): string
    {
        return $this->bindReference($access, $message, $input,
            fn (Closure $work) => $this->policy->withChannel($access, $channel, function (array $candidate) use ($channel, $access, $work) {
                if ($candidate['company_id'] !== $access->companyId
                    || !in_array('send', $this->chat?->allowedActions($candidate['channel_kind'], $candidate['channel_role']) ?? [], true)) {
                    throw ResolveFilesPointerClient::denied();
                }
                return $work($channel, $candidate['acl_version']);
            }, write: true), false);
    }

    public function channelReference(MessengerAccess $access, string $operation): ?array
    {
        $access->require('comms.messenger.enabled');
        $access->require('messenger.channel.read');
        $ref = $this->transactions->run($access->scope, fn () => $this->attachments->reference($operation));
        if ($ref === null) {
            return null;
        }
        $channel = $ref['channel_id'];

        return $this->readReference($access, $operation, $ref['message_id'],
            fn (Closure $work) => $this->policy->withChannel($access, $channel,
                static fn (array $candidate) => $candidate['company_id'] === $access->companyId
                    ? $work($channel, $candidate['acl_version']) : throw ResolveFilesPointerClient::denied()), false);
    }

    public function readReference(MessengerAccess $access, string $operation, string $message, Closure $gate, bool $entity): array
    {
        $snapshot = function (string $channel, int $epoch) use ($operation, $message, $entity): array {
            $ref = $this->attachments->reference($operation, $entity ? $channel : null, $message);
            if ($ref === null || ($ref['channel_id'] ?? $ref['entity_channel_id']) !== $channel) {
                throw ResolveFilesPointerClient::denied();
            }

            return [$ref, $epoch];
        };
        $before = $gate($snapshot);
        $receipt = ($this->files ?? throw ResolveFilesPointerClient::denied())->resolve($access, $operation, $before[0]);
        if ($before !== $gate($snapshot) || strtotime($receipt['expiresAt']) <= time()) {
            throw ResolveFilesPointerClient::denied();
        }

        return ['id' => $operation, 'nodeId' => $before[0]['node_id'], 'mode' => $before[0]['link_mode'],
            'revisionId' => $receipt['revisionId'], 'revisionKind' => $receipt['revisionKind']];
    }
}
