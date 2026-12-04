<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRequestRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\PipelineRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\TimelineRepository;
use FlexCrm\Modules\Sales\Domain\Conversation\ConversationChannel;
use FlexCrm\Modules\Sales\Domain\Conversation\InboundConversation;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class IngestOmnichannelConversationInput
{
    public function __construct(
        public string $channel,
        public string $threadKey,
        public string $receivedAtIso,
        public string $subject,
        public ?string $externalChannel = null,
        public ?string $messengerChannelId = null,
        public ?string $identityType = null,
        public ?string $normalizedIdentity = null,
        public int $deadlineRemainingMs = 5000,
    ) {}
}

final readonly class IngestOmnichannelConversationOutput
{
    public function __construct(
        public string $requestId,
        public string $activityId,
        public string $channel,
        public string $threadKey,
        public string $status,
    ) {}
}

/**
 * Wire-only omnichannel conversation ingestion replacing legacy `CrmConversationWireController`.
 * Enforces canonical `FlexCrm-*` headers (rejecting conflicting legacy headers) and `>= 151ms` receiver budget.
 */
#[Operation(
    id: 'sales.conversations.ingest_wire',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Wire-only omnichannel conversation ingestion routing into sales.requests and sales.activities.',
)]
#[ExposeWire(
    path: '/internal/v1/sales/conversations/ingest',
    allowedCallers: ['messenger'],
    mutation: true,
    minCallerBudgetMs: 201,
    minReceiverBudgetMs: 151,
)]
#[RequiresPermission(permissionKey: 'wire.sales.ingest_conversation')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class IngestOmnichannelConversationAction
{
    public const int MIN_RECEIVER_BUDGET_MS = 151;

    public function __construct(
        private LeadRequestRepository $requests,
        private PipelineRepository $pipelines,
        private TimelineRepository $timeline,
    ) {}

    /**
     * Validates Wire transport headers and remaining deadline budget before invoking `execute()`.
     *
     * @param array<string, string|list<string>> $headers
     */
    public static function assertWireBoundaryHeaders(array $headers): void
    {
        $canonicalLower = [];
        $legacyPrefix = 'x-'.'flexcrm-';

        foreach ($headers as $rawName => $rawValue) {
            $lower = strtolower((string) $rawName);
            $val = is_array($rawValue) ? ($rawValue[0] ?? '') : $rawValue;
            if (str_starts_with($lower, 'flexcrm-')) {
                $canonicalLower[$lower] = (string) $val;
            } elseif (str_starts_with($lower, $legacyPrefix)) {
                $mapped = substr($lower, 2);
                if (isset($canonicalLower[$mapped]) && $canonicalLower[$mapped] !== (string) $val) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'wire.header_conflict',
                        detail: sprintf('Conflicting Wire headers "%s" and "%s".', $mapped, $lower),
                        httpStatusOverride: 400,
                    );
                }
            }
        }

        // Check reverse order (legacy encountered before canonical)
        foreach ($headers as $rawName => $rawValue) {
            $lower = strtolower((string) $rawName);
            if (! str_starts_with($lower, $legacyPrefix)) {
                continue;
            }
            $mapped = substr($lower, 2);
            $val = is_array($rawValue) ? ($rawValue[0] ?? '') : $rawValue;
            if (isset($canonicalLower[$mapped]) && $canonicalLower[$mapped] !== (string) $val) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'wire.header_conflict',
                    detail: sprintf('Conflicting Wire headers "%s" and "%s".', $mapped, $lower),
                    httpStatusOverride: 400,
                );
            }
        }

        $deadlineRaw = $canonicalLower['flexcrm-deadline-remaining-ms'] ?? null;
        if ($deadlineRaw !== null && (int) $deadlineRaw < self::MIN_RECEIVER_BUDGET_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: 'Inbound Wire deadline budget is below 151ms minimum receiver threshold.',
                context: ['remaining_ms' => (int) $deadlineRaw],
                httpStatusOverride: 408,
            );
        }
    }

    #[\NoDiscard]
    public function execute(IngestOmnichannelConversationInput $input, OperationContext $ctx): IngestOmnichannelConversationOutput
    {
        if ($input->deadlineRemainingMs < self::MIN_RECEIVER_BUDGET_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: 'Inbound Wire deadline budget is below 151ms minimum receiver threshold.',
                context: ['remaining_ms' => $input->deadlineRemainingMs],
                httpStatusOverride: 408,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Ingesting omnichannel conversation requires an active company scope.',
        );

        $channel = ConversationChannel::tryFrom(strtolower(trim($input->channel)));
        if ($channel === null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'sales.invalid_conversation_channel',
                detail: 'Unsupported omnichannel conversation channel.',
            );
        }

        $receivedAt = DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $input->receivedAtIso)
            ?: new DateTimeImmutable($input->receivedAtIso);

        $conversation = new InboundConversation(
            channel: $channel,
            threadKey: $input->threadKey,
            receivedAt: $receivedAt,
            externalChannel: $input->externalChannel,
            chatomChannelId: $input->messengerChannelId,
            identityType: $input->identityType,
            normalizedIdentity: $input->normalizedIdentity,
        );

        $pipeline = $this->pipelines->findDefaultPipeline($companyId);
        $pipelineId = $pipeline !== null ? (string) $pipeline['id'] : UuidV7::generate();
        $openStage = $pipeline !== null ? $this->pipelines->findStageBySemantics($companyId, $pipelineId, 'open') : null;
        $stageId = $openStage !== null ? (string) $openStage['id'] : $pipelineId;

        $requestId = UuidV7::generate();
        $this->requests->create([
            'id' => $requestId,
            'company_id' => $companyId,
            'pipeline_id' => $pipelineId,
            'stage_id' => $stageId,
            'owner_user_id' => $ctx->actorUserId->value,
            'title' => trim($input->subject) !== '' ? trim($input->subject) : 'Inbound '.$conversation->channel->value,
            'status' => 'new',
            'source_channel' => $conversation->channel->value,
            'contact_payload' => $conversation->identityType !== null
                ? [$conversation->identityType => $conversation->normalizedIdentity]
                : [],
        ], $ctx);

        $activityId = UuidV7::generate();
        $this->timeline->recordActivity([
            'id' => $activityId,
            'company_id' => $companyId,
            'entity_type' => 'sales.request',
            'entity_id' => $requestId,
            'actor_id' => $ctx->actorUserId->value,
            'activity_kind' => 'inbound_'.$conversation->channel->value,
            'subject' => trim($input->subject) !== '' ? trim($input->subject) : 'Inbound message',
            'payload' => [
                'thread_key' => $conversation->threadKey,
                'channel' => $conversation->channel->value,
                'messenger_channel_id' => $conversation->chatomChannelId,
            ],
            'created_at' => $receivedAt->format('Y-m-d\TH:i:s\Z'),
        ]);

        return new IngestOmnichannelConversationOutput(
            requestId: $requestId,
            activityId: $activityId,
            channel: $conversation->channel->value,
            threadKey: $conversation->threadKey,
            status: 'ingested',
        );
    }
}
