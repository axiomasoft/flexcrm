<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Sales\Application\Dtos\ReadQualificationInput;
use FlexCrm\Modules\Sales\Application\Lead\Ports\LeadModeRepository;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesRecordFields;
use FlexCrm\Modules\Sales\Application\Stage\Services\StageTransitioner;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\ReadQualificationRepository;

final readonly class ReadQualificationAction
{
    public function __construct(
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private LeadModeRepository $leadMode,
        private ReadQualificationRepository $repository,
    ) {}

    /** @return array{data: list<array<string, mixed>>, meta: array<string, mixed>} */
    public function execute(ReadQualificationInput $input): array
    {
        $readableFields = SalesRecordFields::readable(SalesEntity::Request);
        $auth = $this->access->prepare('sales.request.view', $readableFields, collection: true);

        // FLS Anti-Oracle: reject any filter referencing a Hidden or Masked field BEFORE any SQL executes.
        foreach ($input->filteredFields() as $field) {
            $mode = $auth->fields->mode($field);
            if ($mode === FieldPolicyMode::Hidden || $mode === FieldPolicyMode::Masked) {
                throw SalesProblems::fromCode(
                    'fls_filter_forbidden',
                    403,
                    sprintf('Filtering by restricted field "%s" is forbidden.', $field),
                );
            }
        }

        // Probe screen capabilities at transaction level 0 (outside DB transaction).
        $canManageLeadMode = $this->hasCapability('sales.pipeline.manage');
        $canCreateRequest = $this->hasCapability('sales.request.create');
        $canClaimConversation = $this->hasCapability('sales.conversation.edit');
        $canCreateLead = $this->hasCapability('sales.lead.create');
        $canCreateDeal = $this->hasCapability('sales.deal.create');

        [$leadModeEnabled, $openLegacyLeadsCount, $rows, $hasMore] = $this->access->execute(
            $auth,
            function () use ($input): array {
                $enabled = $this->leadMode->enabled();
                $openLeads = $this->leadMode->countOpenLeads();
                $page = $this->repository->page($input);

                return [$enabled, $openLeads, $page['rows'], $page['has_more']];
            },
        );

        $conversionTargetForMode = $leadModeEnabled ? 'lead' : 'deal';
        $canCreateTarget = $leadModeEnabled ? $canCreateLead : $canCreateDeal;
        $nextCursor = ($hasMore && $rows !== []) ? (string) $rows[count($rows) - 1]['id'] : null;

        $pending = [];
        foreach ($rows as $row) {
            $facts = StageTransitioner::facts($row);
            try {
                $rowAuth = $this->access->prepare('sales.request.view', $readableFields, resource: $facts);
            } catch (WireError|DomainProblem $error) {
                if (self::hidden($error)) {
                    continue;
                }
                throw $error;
            }

            $convertibleStatus = in_array(
                'converted',
                SalesEntity::Request->transitions()[(string) $row['status']] ?? [],
                true,
            );
            $canConvert = $convertibleStatus
                && $canCreateTarget
                && $this->hasCapability('sales.request.edit', $facts);
            $conversionTarget = $canConvert ? $conversionTargetForMode : null;

            $pending[] = [$row, $facts, $rowAuth, $canConvert, $conversionTarget];
        }

        $visible = [];
        if ($pending !== []) {
            $ids = array_map(static fn (array $item): string => (string) $item[0]['id'], $pending);
            $conversationIds = array_values(array_filter(
                array_map(static fn (array $item): mixed => $item[0]['conversation_id'] ?? null, $pending),
                static fn (mixed $v): bool => is_string($v) && $v !== '',
            ));

            [$fresh, $conversationFacts] = $this->access->execute($auth, fn (): array => [
                $this->repository->findVisibleByIds($ids),
                $this->repository->conversationFactsByIds($conversationIds),
            ]);
            $visibleConversations = [];
            foreach ($conversationFacts as $conversationId => $facts) {
                try {
                    // A source reference is projected only after the same resource
                    // admission used by conversation operations succeeds.
                    $this->access->prepare('sales.conversation.edit', [], resource: $facts);
                    $visibleConversations[$conversationId] = true;
                } catch (WireError|DomainProblem $error) {
                    if (!self::hidden($error)) {
                        throw $error;
                    }
                }
            }

            foreach ($pending as [$snapshot, $facts, $rowAuth, $canConvert, $conversionTarget]) {
                try {
                    $record = $this->access->execute($rowAuth, function () use ($fresh, $snapshot, $facts): array {
                        $current = $fresh[(string) $snapshot['id']]
                            ?? throw SalesProblems::fromCode('resource_not_found', 404, 'The CRM request is unavailable.');
                        if (StageTransitioner::facts($current) !== $facts) {
                            throw SalesProblems::fromCode('authorization_changed', 409, 'The CRM request changed. Refresh and retry.');
                        }

                        return $current;
                    });
                } catch (WireError|DomainProblem $error) {
                    if (self::hidden($error)) {
                        continue;
                    }
                    throw $error;
                }

                $projected = $this->fields->projectRead(
                    $rowAuth->fields,
                    SalesRecordFields::project(SalesEntity::Request, $record),
                );
                $convId = isset($record['conversation_id']) && is_string($record['conversation_id'])
                    ? $record['conversation_id']
                    : null;
                $projected['canConvert'] = $canConvert;
                $projected['conversionTarget'] = $conversionTarget;
                $projected['sourceRef'] = ($convId !== null && isset($visibleConversations[$convId]))
                    ? ['type' => 'conversation', 'id' => $convId]
                    : null;

                $visible[] = $projected;
            }
        }

        return [
            'data' => $visible,
            'meta' => [
                'lead_mode' => $leadModeEnabled ? 'enabled' : 'graceful_drain',
                'lead_mode_enabled' => $leadModeEnabled,
                'open_legacy_leads_count' => $openLegacyLeadsCount,
                'can_manage_lead_mode' => $canManageLeadMode,
                'can_create_request' => $canCreateRequest,
                'can_claim_conversation' => $canClaimConversation,
                'next_cursor' => $nextCursor,
            ],
        ];
    }

    /** @param array<string, mixed>|null $resource */
    private function hasCapability(string $permission, ?array $resource = null): bool
    {
        try {
            $this->access->prepare($permission, [], resource: $resource, collection: $resource === null);

            return true;
        } catch (WireError|DomainProblem $error) {
            if (self::denied($error)) {
                return false;
            }

            throw $error;
        }
    }

    private static function hidden(WireError|DomainProblem $error): bool
    {
        $code = $error instanceof DomainProblem ? ($error->legacyV1Code() ?? $error->errorCode) : $error->errorCode;

        return in_array($code, ['authorization_denied', 'resource_not_found'], true);
    }

    private static function denied(WireError|DomainProblem $error): bool
    {
        if ($error instanceof DomainProblem) {
            if (in_array($error->httpStatus(), [403, 404], true)) {
                return true;
            }
            $code = $error->legacyV1Code() ?? $error->errorCode;
        } else {
            if (in_array($error->status, [403, 404], true)) {
                return true;
            }
            $code = $error->errorCode;
        }

        return in_array($code, [
            'authorization_denied',
            'resource_not_found',
            'tariff_feature_disabled',
            'seat_frozen_over_quota',
        ], true);
    }
}
