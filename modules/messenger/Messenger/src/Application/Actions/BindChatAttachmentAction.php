<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{BindChatAttachmentInput, BindChatAttachmentOutput};
use FlexCrm\Modules\Messenger\Application\Ports\AttachmentRepository;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'messenger.messages.bind_attachment',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Bind a malware-scanned Vaulter pointer attachment to a message.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/messenger/messages/{messageId}/attachments', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/messenger/messages/bind-attachment', allowedCallers: ['messenger', 'ai'])]
#[ExposeMcp(name: 'messenger_discussion_bind_attachment', description: 'Bind a scanned Vaulter file or voice pointer to a message.')]
#[RequiresPermission('messenger.message.attach')]
#[RequiresEntitlement(featureKey: 'messenger.core.enabled', appSlot: 'plan:base')]
final readonly class BindChatAttachmentAction
{
    public function __construct(private ?AttachmentRepository $attachments = null) {}

    #[\NoDiscard]
    public function execute(BindChatAttachmentInput $input, OperationContext $ctx): BindChatAttachmentOutput
    {
        if (!Uuid::isValid($input->messageId) || !Uuid::isValid($input->uploadId) || trim($input->pointer) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_attachment_payload', 'Attachment binding payload is invalid.');
        }
        if ($this->attachments === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.attachments_unavailable', 'Attachment repository is unavailable.');
        }

        $clean = $this->attachments->cleanAttachment($input->uploadId);
        if ($clean === null || ($clean['message_id'] ?? null) !== $input->messageId || ($clean['pointer'] ?? '') !== $input->pointer) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.attachment_not_clean', 'Attachment must be scanned clean and match the Vaulter pointer.');
        }

        return new BindChatAttachmentOutput($input->uploadId, $input->messageId, 'clean');
    }
}
