<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Wire;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Sales\Application\Actions\RecordCampaignClickReceiptAction;
use FlexCrm\Modules\Sales\Application\Actions\RecordCampaignDeliveryOutcomeAction;
use FlexCrm\Modules\Sales\Application\Activity\Services\CreateActivityService;
use FlexCrm\Modules\Sales\Application\Analytics\Actions\ReadCrmAnalyticsAction;
use FlexCrm\Modules\Sales\Application\Company\Actions\ReadCrmRecordsAction;
use FlexCrm\Modules\Sales\Application\Conversation\Actions\ClaimConversationAction;
use FlexCrm\Modules\Sales\Application\Deal\Actions\ReplaceDealItemsAction;
use FlexCrm\Modules\Sales\Application\Deal\Services\DealQuoteLinks;
use FlexCrm\Modules\Sales\Application\Duplicate\Services\DuplicateMatcher;
use FlexCrm\Modules\Sales\Application\Health\Actions\ReadAccountHealthAction;
use FlexCrm\Modules\Sales\Application\Merge\Services\EntityMergeService;
use FlexCrm\Modules\Sales\Application\Request\Services\ConvertRequestService;
use FlexCrm\Modules\Sales\Application\Stage\Actions\CreateSalesRecordAction;
use FlexCrm\Modules\Sales\Application\Stage\Actions\ReadSalesRecordAction;
use FlexCrm\Modules\Sales\Application\Timeline\Actions\AddTimelineNoteAction;
use FlexCrm\Modules\Sales\Application\Timeline\Actions\ReadTimelineAction;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use FlexCrm\Modules\Sales\Contracts\StageTransitionGuard;
use FlexCrm\Modules\Sales\Domain\Activity\ActivityInput;
use FlexCrm\Modules\Sales\Domain\Analytics\AnalyticsReport;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineCursor;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineVisibility;
use FlexCrm\Modules\Sales\Presentation\Http\Requests\CrmRecordInput;
use FlexCrm\Modules\Sales\Presentation\Http\Resources\CrmRecordResource;
use FlexCrm\Modules\Workflows\Application\Runtime\Actions\StartWorkflowAction;
use FlexCrm\Modules\Workflows\Application\Runtime\Actions\SignalWorkflowAction;
use FlexCrm\Modules\Tasks\Application\Task\Actions\ReadTaskAction;
use FlexCrm\Modules\Tasks\Application\Template\Actions\InstantiateTaskTemplateAction;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use LogicException;

final readonly class CrmProductWireHandlers
{
    public function __construct(
        private Container $services,
        private ScopedDatabasePort $database,
        private WireCommandStore $replay = new WireCommandStore('crm', 'crm_inbox_wire_commands', false),
    ) {}

    public function execute(WireCall $call): WireResult
    {
        $input = json_decode(json_encode($call->payload(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        // Existing CRM commands own their atomic, nonblocking replay in the authorized write transaction.
        $subject = $call->context;
        $key = 'wire:'.hash('sha256', json_encode([
            $call->operation->name, $call->idempotencyKey, $subject->incarnation, $subject->issuerCell,
            $subject->actorId, $subject->scopeId, $subject->scopeMode->value, $subject->activeRoleId, $subject->activeRoleSlug,
        ], JSON_THROW_ON_ERROR));
        $command = ['key' => $key, 'hash' => $call->inputHash->value];
        $wireResult = null;
        $once = function (callable $work) use ($call, &$wireResult): array {
            $wireResult = $this->once($call, $work);

            return (array) $wireResult->data;
        };
        $result = match ($call->operation->name) {
            'crm.crm.search_entities' => $this->search($input, $call),
            'crm.crm.get_entity_summary' => $this->entity($input['entity_type'], strtolower($input['entity_id'])),
            'crm.crm.get_timeline' => $this->timeline($input),
            'crm.crm.check_duplicates' => ['matches' => $this->services->make(DuplicateMatcher::class)->match(
                RecordType::from($input['entity_type']), array_diff_key($input, ['entity_type' => true]))],
            'crm.crm.get_analytics' => $this->analytics($input),
            'crm.crm.create_request' => $this->create($input, $command),
            'crm.crm.append_timeline_entry' => $this->services->make(AddTimelineNoteAction::class)->execute(
                self::target($input), TimelineVisibility::from($input['visibility_scope'] ?? 'public_to_record'), $input['body'], $command),
            'crm.crm.create_activity' => $this->services->make(CreateActivityService::class)->execute(self::activity($input), $command),
            'crm.crm.convert_request' => $this->convert(SalesEntity::Request, $input, $key),
            'crm.crm.convert_lead' => $this->convert(SalesEntity::Lead, $input, $key),
            'crm.crm.move_deal_stage' => $this->services->make(StageTransitionGuard::class)->move(
                SalesEntity::Deal, strtolower($input['deal_id']), strtolower($input['stage_id']), $input['version'],
                $input['status'] ?? null, $input['reopen_reason'] ?? null, $input['lost_reason_id'] ?? null, $command),
            'crm.crm.update_deal_items' => $this->services->make(ReplaceDealItemsAction::class)->execute(
                strtolower($input['deal_id']), $input['version'], $input['items'], $input['doc_discount_type'] ?? 'none',
                $input['doc_discount_bps'] ?? 0, ZeroFloatAssertion::parseMinorUnitsInt($input['doc_discount_minor'] ?? 0), $command),
            'crm.crm.attach_quote_items' => $this->services->make(DealQuoteLinks::class)
                ->sync(strtolower($input['deal_id']), strtolower($input['quote_id']), $command),
            'crm.crm.merge_entities' => $this->merge($input, $command),
            'crm.crm.claim_conversation' => $this->services->make(ClaimConversationAction::class)->execute(
                null, strtolower($input['conversation_id']), $input['version'], $command) ?? throw self::missing(),
            'crm.tasks.create_from_template' => $this->services->make(InstantiateTaskTemplateAction::class)->execute(
                strtolower($input['template_id']), strtolower($input['project_id']), new DateTimeImmutable($input['anchor_at']),
                $once),
            'crm.tasks.trigger_approval_chain' => $this->startApproval($input, $key, $once),
            'crm.processes.signal_instance' => $this->services->make(SignalWorkflowAction::class)->execute(
                $call->context->issuerCell === 'comms' ? 'wait_callback' : 'wait_event', strtolower($input['instance_id']), $input['signal'],
                $key, $input['payload'] ?? [], $once),
            'crm.crm.record_campaign_delivery_receipt' => $once(fn (): array => $this->services->make(RecordCampaignDeliveryOutcomeAction::class)->execute(
                attemptId: strtolower((string) $input['attempt_id']),
                eventId: strtolower((string) $input['event_id']),
                outcome: (string) $input['outcome'],
                occurredAt: (string) $input['occurred_at'],
                reason: isset($input['reason']) ? (string) $input['reason'] : null,
            )),
            'crm.crm.record_campaign_click_receipt' => $once(fn (): array => $this->services->make(RecordCampaignClickReceiptAction::class)->execute(
                attemptId: strtolower((string) $input['attempt_id']),
                eventId: strtolower((string) $input['event_id']),
                occurredAt: (string) $input['occurred_at'],
                intakeChannel: isset($input['intake_channel']) ? (string) $input['intake_channel'] : null,
            )),
            default => throw new LogicException('A published CRM Wire operation has no handler.'),
        };

        return $wireResult ?? WireResult::applied((object) $result);
    }

    private function entity(string $type, string $id): array
    {
        $base = RecordType::tryFrom($type);
        if ($base === null) {
            return $this->services->make(ReadSalesRecordAction::class)->execute(SalesEntity::from($type), $id);
        }
        $row = $this->services->make(ReadCrmRecordsAction::class)->show($base, CrmRecordInput::fields($base), $id);

        return $this->project($base, $row);
    }

    private function search(array $input, WireCall $call): array
    {
        [$table, $field] = match ($input['entity_type']) {
            'company' => ['crm.crm_companies', 'name'],
            'contact' => ['crm.crm_contacts', 'full_name'],
            'request' => ['crm.crm_requests', 'subject'],
            'lead' => ['crm.crm_leads', 'title'],
            'deal' => ['crm.crm_deals', 'title'],
        };
        $after = $input['after'] ?? null;
        if ($after !== null && !Str::isUuid($after)) {
            throw SalesProblems::invalidInput();
        }
        $access = $this->services->make(AccessPipeline::class);
        $grant = $access->prepare('crm.'.$input['entity_type'].'.view', ['id', $field],
            query: ['filter' => [$field => $input['query']]], collection: true);
        $pattern = '%'.addcslashes($input['query'], '%_\\').'%';
        $limit = $input['limit'] ?? 50;
        $matches = [];
        do {
            $ids = $access->execute($grant, static fn (Connection $db): array => $db->table($table)->useWritePdo()
                ->whereNull('archived_at')->whereLike($field, $pattern)
                ->when($after !== null, static fn ($query) => $query->where('id', '>', $after))
                ->orderBy('id')->limit(51)->pluck('id')->all());
            foreach ($ids as $id) {
                if (count($matches) === $limit) {
                    return ['records' => $matches, 'next_cursor' => $after];
                }
                $call->deadline->statementTimeoutMs();
                $after = $id;
                try {
                    $record = $this->entity($input['entity_type'], $id);
                    if (isset($record['id'], $record[$field])) {
                        $matches[] = $record;
                    }
                } catch (DomainProblem|WireError $error) {
                    if (!in_array(($error instanceof DomainProblem ? $error->httpStatus() : $error->status), [403, 404], true)) {
                        throw $error;
                    }
                }
            }
        } while (count($ids) === 51);

        return ['records' => $matches, 'next_cursor' => null];
    }

    private function project(RecordType $type, array $row): array
    {
        return (new CrmRecordResource($row['record'], $type, $row['policy'],
            $this->services->make(FieldPolicyEnforcer::class)))->resolve($this->services->make(Request::class));
    }

    private function timeline(array $input): array
    {
        $include = str_replace('contacts', 'contact', $input['include_related'] ?? '');
        $cursor = isset($input['after_id'])
            ? new TimelineCursor(strtolower($input['after_id']), new DateTimeImmutable($input['after_at'])) : null;

        return $this->services->make(ReadTimelineAction::class)->execute(self::target($input), $cursor,
            $include === '' ? [] : array_unique(explode(',', $include)));
    }

    private function analytics(array $input): array
    {
        if ($input['report'] === 'health') {
            if (!isset($input['crm_company_id'])) {
                throw SalesProblems::invalidInput();
            }

            return ['health' => $this->services->make(ReadAccountHealthAction::class)->execute(strtolower($input['crm_company_id']))];
        }

        return ['records' => $this->services->make(ReadCrmAnalyticsAction::class)->execute(
            AnalyticsReport::from($input['report']), $input['date'] ?? null)];
    }

    private function create(array $input, array $command): array
    {
        if (isset($input['estimated_amount_minor'])) {
            $input['estimated_amount_minor'] = ZeroFloatAssertion::parseMinorUnitsInt($input['estimated_amount_minor']);
        }

        return $this->services->make(CreateSalesRecordAction::class)->execute(
            SalesEntity::Request, $input, $command['key'], $command['hash']);
    }

    private function convert(SalesEntity $source, array $input, string $key): array
    {
        $id = strtolower($input[$source->value.'_id']);
        unset($input[$source->value.'_id']);

        return $this->services->make(ConvertRequestService::class)->convert($id, $key, json_encode($input, JSON_THROW_ON_ERROR), $source);
    }

    private function merge(array $input, array $command): array
    {
        $survivor = strtolower($input['survivor_id']);
        $this->services->make(EntityMergeService::class)->merge(
            RecordType::from($input['entity_type']), $survivor, strtolower($input['victim_id']), $command);

        return ['survivor_id' => $survivor];
    }

    private function startApproval(array $input, string $key, \Closure $once): array
    {
        $this->services->make(ReadTaskAction::class)->execute(strtolower($input['task_id']));

        return $this->services->make(StartWorkflowAction::class)->execute(
            strtolower($input['definition_id']), 'task', strtolower($input['task_id']), $key, [],
            $once);
    }

    private function once(WireCall $call, callable $work): WireResult
    {
        $db = $this->database->connection();
        $this->replay->tryLock($db, $call);
        $result = $this->replay->observeReplay($db, $call);
        if ($result !== null) {
            return $result;
        }
        $result = WireResult::applied((object) $work());
        $this->replay->remember($db, $call, $result);

        return $result;
    }

    private static function activity(array $input): ActivityInput
    {
        $date = static fn (string $key): ?DateTimeImmutable => isset($input[$key]) ? new DateTimeImmutable($input[$key]) : null;

        return new ActivityInput(
            $input['activity_type'], $input['status'], $input['direction'], $input['subject'], array_map(self::target(...), $input['targets']),
            $input['description'] ?? null, $date('scheduled_at'), $date('due_at'), $date('completed_at'), $input['duration_sec'] ?? null,
            $input['is_private'] ?? false, $input['calendar_event_id'] ?? null, $input['email_meta'] ?? null,
        );
    }

    private static function target(array $input): TimelineTarget
    {
        return new TimelineTarget($input['entity_type'], strtolower($input['entity_id']), $input['is_primary'] ?? false);
    }

    private static function missing(): DomainProblem
    {
        return SalesProblems::fromCode('resource_not_found', 404, 'The requested CRM record is unavailable.');
    }
}
