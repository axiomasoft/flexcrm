<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{AppendStructuredBlocksInput, AppendStructuredBlocksOutput};
use FlexCrm\Modules\Messenger\Application\Ports\{ChannelRepository, ChatGateway, SpaceChatGateway};
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use JsonException;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'messenger.messages.append_structured_blocks',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Persist structured UI blocks from the AI cell into Chatom without exposing Chatom outside Messenger.',
)]
#[ExposeWire(path: '/internal/v1/messenger/messages/append-structured-blocks', allowedCallers: ['ai'])]
#[RequiresPermission('wire.messenger.append_blocks')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class AppendStructuredBlocksAction
{
    /** @var list<string> */
    public const array ALLOWED_SPACES = ['default', 'entity_discussions', 'omnichannel'];

    /** @var list<string> */
    public const array ALLOWED_BLOCK_TYPES = [
        'agentools.ai-citation',
        'artifact-ref',
        'action-ref',
        'agentools.artifact-ref',
        'agentools.action-ref',
    ];

    private const string MARKDOWN_IMAGE_EXFIL_PATTERN = '/!\[[^\]]*\]\(\s*https?:\/\//i';

    public function __construct(
        private ?SpaceChatGateway $chat = null,
        private ?ChatGateway $defaultChat = null,
        private ?ChannelRepository $channels = null,
    ) {}

    #[\NoDiscard]
    public function execute(AppendStructuredBlocksInput $input, OperationContext $ctx): AppendStructuredBlocksOutput
    {
        return $this->executeInSpace($input, $ctx, 'default', null);
    }

    #[\NoDiscard]
    public function executeInSpace(
        AppendStructuredBlocksInput $input,
        OperationContext $ctx,
        string $space = 'default',
        ?string $runId = null,
    ): AppendStructuredBlocksOutput {
        if (!Uuid::isValid($input->channelId) || trim($input->clientMessageId) === '' || strlen($input->clientMessageId) > 128
            || $input->blocksJson === []) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_structured_blocks', 'Structured blocks payload is invalid.');
        }

        if (!in_array($space, self::ALLOWED_SPACES, true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_space', sprintf('Chatom space "%s" is not allowed.', $space));
        }

        if ($runId !== null && (!Uuid::isValid($runId) || $runId === $input->channelId)) {
            throw new DomainProblem(
                ProblemCategory::Authorization,
                'messenger.unverified_run_channel_binding',
                'A verified target channel distinct from run_id is required.',
            );
        }

        $decodedBlocks = $this->decodeAndValidateBlocks($input->blocksJson);
        $fallbackBody = json_encode($decodedBlocks, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($space === 'default') {
            if ($this->defaultChat === null || $this->channels === null) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.chat_unavailable', 'Default chat gateway or channel repository is unavailable.');
            }

            $this->assertDefaultChannelMembership($input->channelId, $ctx);
            $message = $this->defaultChat->sendStructuredBlocks(
                $ctx->actorUserId->value,
                $input->channelId,
                $fallbackBody,
                $decodedBlocks,
                $input->clientMessageId,
                $runId,
            );
        } else {
            if ($this->chat === null) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.chat_unavailable', 'Space chat gateway is unavailable.');
            }

            $metadata = ['blocks' => $decodedBlocks];
            if ($runId !== null) {
                $metadata['run_id'] = $runId;
            }
            $message = $this->chat->sendToSpace(
                $space,
                $ctx->actorUserId->value,
                $input->channelId,
                $fallbackBody,
                $input->clientMessageId,
                $metadata,
            );
        }

        return new AppendStructuredBlocksOutput(
            (string) ($message['id'] ?? ''),
            (string) ($message['channel_id'] ?? $input->channelId),
            (int) ($message['position'] ?? 1),
        );
    }

    /**
     * @param list<string> $blocksJson
     * @return list<array<string, mixed>>
     */
    private function decodeAndValidateBlocks(array $blocksJson): array
    {
        $decoded = [];
        foreach ($blocksJson as $raw) {
            try {
                $block = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_structured_blocks', 'Malformed JSON structured block.');
            }
            if (!is_array($block) || !is_string($block['type'] ?? null)
                || !in_array($block['type'], self::ALLOWED_BLOCK_TYPES, true)
                || !isset($block['data']) || !is_array($block['data'])) {
                throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_structured_blocks', 'Unsupported or malformed structured block.');
            }
            $this->assertNoMarkdownImageExfiltration($block);
            $decoded[] = $block;
        }

        return $decoded;
    }

    private function assertDefaultChannelMembership(string $channelId, OperationContext $ctx): void
    {
        $actorId = $ctx->actorUserId->value;
        $companyId = $ctx->activeCompanyId?->value;
        $channel = $this->channels?->forMember($channelId, $actorId);
        if ($channel === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Sender is not a member of the target channel.');
        }
        if (($channel['company_id'] ?? null) !== null && $channel['company_id'] !== $companyId) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Target channel belongs to another company.');
        }

        $this->channels?->lock($channelId);
        $channel = $this->channels?->forMember($channelId, $actorId);
        if ($channel === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Sender is not a member of the target channel.');
        }
        if ((bool) ($channel['is_frozen'] ?? false) || ($channel['archived_at'] ?? null) !== null || ($channel['locked_at'] ?? null) !== null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_frozen', 'Channel is frozen, archived, or locked.');
        }
    }

    /** @param array<array-key, mixed> $node */
    private function assertNoMarkdownImageExfiltration(array $node): void
    {
        foreach ($node as $value) {
            if (is_string($value) && preg_match(self::MARKDOWN_IMAGE_EXFIL_PATTERN, $value) === 1) {
                throw new DomainProblem(ProblemCategory::Validation, 'messenger.markdown_exfiltration_blocked', 'External Markdown image URLs in structured blocks are forbidden.');
            }
            if (is_array($value)) {
                $this->assertNoMarkdownImageExfiltration($value);
            }
        }
    }
}
