<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Consumers;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Application\Conversation\Actions\ClaimConversationAction as LegacyClaimConversationAction;
use FlexCrm\Modules\Sales\Application\Conversation\Actions\ResolveInboundConversationAction as LegacyResolveInboundAction;
use FlexCrm\Modules\Sales\Application\Dtos\CheckEntitiesExistBatchInput;
use FlexCrm\Modules\Sales\Application\Dtos\CheckEntitiesExistBatchOutput;
use FlexCrm\Modules\Sales\Application\Dtos\ClaimConversationInput;
use FlexCrm\Modules\Sales\Application\Dtos\ClaimConversationOutput;
use FlexCrm\Modules\Sales\Application\Dtos\ResolveInboundConversationInput;
use FlexCrm\Modules\Sales\Application\Dtos\ResolveInboundConversationOutput;
use FlexCrm\Modules\Sales\Application\Ports\InboundConversationResolution;
use FlexCrm\Modules\Sales\Application\Wakeups\Ports\RelationsSweep;
use FlexCrm\Modules\Sales\Domain\Contact\ChannelNormalizer;
use FlexCrm\Modules\Sales\Domain\Conversation\ConversationChannel;
use FlexCrm\Modules\Sales\Domain\Conversation\InboundConversation;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Relation\RelationEndpoint;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class PgInboundConversationResolution implements InboundConversationResolution
{
    public function __construct(
        private ScopedDatabasePort $database,
        private LegacyResolveInboundAction $resolve,
        private RelationsSweep $entities,
        private LegacyClaimConversationAction $claim,
    ) {}

    public function resolveInbound(ResolveInboundConversationInput $input, OperationContext $ctx): ResolveInboundConversationOutput
    {
        $company = $ctx->activeCompanyId?->value;
        if ($company === null) {
            throw SalesProblems::fromCode('issuer_forbidden', 403, 'Company scope is required.');
        }

        $identity = $input->email !== null ? 'email' : ($input->phone !== null ? 'phone' : null);
        $inbound = new InboundConversation(
            ConversationChannel::from($input->channelType),
            $input->externalThreadKey,
            new DateTimeImmutable($input->receivedAt),
            $input->externalChannelId,
            $input->chatomChannelId,
            $identity,
            match ($identity) {
                'email' => ChannelNormalizer::email((string) $input->email),
                'phone' => ChannelNormalizer::phone((string) $input->phone),
                null => null,
            },
        );

        $receipt = $this->database->run(fn (): array => $this->resolve->execute($this->database->connection(), $company, $inbound));

        return new ResolveInboundConversationOutput(
            (string) ($receipt['id'] ?? $receipt['conversation_id'] ?? ''),
            (string) ($receipt['status'] ?? 'open'),
            (bool) ($receipt['reopened'] ?? false),
            (bool) ($receipt['needs_disambiguation'] ?? false),
        );
    }

    public function existsBatch(CheckEntitiesExistBatchInput $input, OperationContext $ctx): CheckEntitiesExistBatchOutput
    {
        $company = $ctx->activeCompanyId?->value;
        if ($company === null || count($input->refs) > 500) {
            throw SalesProblems::invalidInput();
        }

        $refs = [];
        foreach ($input->refs as $ref) {
            $endpoint = new RelationEndpoint($ref->entityType, strtolower($ref->entityId));
            $refs[] = ['entity_type' => $endpoint->type, 'entity_id' => $endpoint->id];
        }

        $present = $this->database->run(fn (): array => $this->entities->existsBatch($this->database->connection(), $company, $refs));
        $existing = $orphaned = [];
        foreach ($refs as $ref) {
            if (($present[$ref['entity_type'].':'.$ref['entity_id']] ?? false) === true) {
                $existing[] = $ref['entity_id'];
            } else {
                $orphaned[] = $ref['entity_id'];
            }
        }

        return new CheckEntitiesExistBatchOutput($existing, $orphaned);
    }

    public function claimConversation(ClaimConversationInput $input, OperationContext $ctx): ClaimConversationOutput
    {
        $claimed = $this->claim->execute(
            $input->departmentId,
            $input->conversationId,
            $input->version,
            [
                'operation_id' => $ctx->operationId->value,
                'idempotency_key' => $ctx->idempotencyKey ?? $ctx->operationId->value,
            ],
        );

        if ($claimed === null) {
            return new ClaimConversationOutput(claimed: false);
        }

        return new ClaimConversationOutput(
            claimed: true,
            conversationId: isset($claimed['id']) ? (string) $claimed['id'] : null,
            status: isset($claimed['status']) ? (string) $claimed['status'] : null,
            assignedUserId: isset($claimed['assigned_user_id']) ? (string) $claimed['assigned_user_id'] : null,
            version: isset($claimed['version']) ? (int) $claimed['version'] : null,
            queueDepartmentId: isset($claimed['queue_department_id']) ? (string) $claimed['queue_department_id'] : null,
        );
    }
}
