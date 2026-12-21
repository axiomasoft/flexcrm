<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Sales\Application\Stage\Services\StageTransitioner;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use Illuminate\Database\Connection;
use Throwable;

final readonly class PreviewDealCloseAction
{
    public function __construct(
        private ScopedDatabasePort $database,
        private AccessPipeline $access,
        private SalesRecordRepository $deals,
    ) {}

    /**
     * @return array{
     *   dealId: string,
     *   targetStageId: string,
     *   currentVersion: int,
     *   canClose: bool,
     *   partial: bool,
     *   blockers: list<array<string, mixed>>,
     *   openTasks: list<array<string, mixed>>,
     *   activeQuotes: list<array<string, mixed>>,
     *   openActivities: list<array<string, mixed>>
     * }
     */
    public function execute(string $dealId, string $targetStageId, int $expectedVersion): array
    {
        $deal = $this->database->run(fn () => $this->deals->find(SalesEntity::Deal, $dealId));
        $facts = StageTransitioner::facts($deal);
        try {
            $grant = $this->access->prepare('crm.deal.move_stage', [], resource: $facts);
        } catch (WireError $e) {
            throw SalesProblems::fromCode($e->errorCode, $e->status, $e->getMessage());
        }

        return $this->access->execute($grant, function (Connection $db) use ($grant, $dealId, $targetStageId, $expectedVersion, $facts): array {
            $current = $this->deals->find(SalesEntity::Deal, $dealId);
            if (StageTransitioner::facts($current) !== $facts) {
                throw SalesProblems::fromCode('authorization_changed', 409, 'The deal changed during authorization.', true);
            }
            $currentVersion = (int) ($current['version'] ?? 0);
            if ($currentVersion !== $expectedVersion) {
                throw SalesProblems::fromCode('version_conflict', 409, 'The deal version does not match.');
            }

            $stage = $db->table('sales.stages')
                ->where('company_id', $grant->companyId)
                ->where('pipeline_id', (string) $current['pipeline_id'])
                ->where('id', $targetStageId)
                ->first(['id', 'code', 'name', 'semantics']);

            if ($stage === null) {
                throw SalesProblems::fromCode('resource_not_found', 404, 'The target stage is unavailable.');
            }

            $blockers = [];
            $partial = false;

            // 1. Open activities linked to this deal
            $openActivities = $db->table('sales.activities as a')
                ->join('sales.activity_targets as t', static function ($join): void {
                    $join->on('t.company_id', '=', 'a.company_id')
                        ->on('t.activity_id', '=', 'a.id');
                })
                ->where('a.company_id', $grant->companyId)
                ->where('t.entity_type', 'deal')
                ->where('t.entity_id', $dealId)
                ->whereNull('a.archived_at')
                ->where('a.status', 'planned')
                ->where(static function ($q) use ($grant): void {
                    $q->where('a.is_private', false)->orWhere('a.owner_id', $grant->actorId);
                })
                ->orderBy('a.scheduled_at')
                ->orderBy('a.id')
                ->limit(50)
                ->get(['a.id', 'a.activity_type', 'a.status', 'a.subject', 'a.scheduled_at', 'a.due_at'])
                ->map(static fn (object $r): array => [
                    'id' => (string) $r->id,
                    'activity_type' => (string) $r->activity_type,
                    'status' => (string) $r->status,
                    'subject' => (string) $r->subject,
                    'starts_at' => $r->scheduled_at !== null ? (string) $r->scheduled_at : null,
                    'ends_at' => $r->due_at !== null ? (string) $r->due_at : null,
                ])
                ->all();

            foreach ($openActivities as $act) {
                $blockers[] = [
                    'kind' => 'open_activity',
                    'activityId' => $act['id'],
                    'subject' => $act['subject'],
                ];
            }

            // 3. Active quotes linked to this deal (Sales permitted projection)
            $activeQuotes = $db->table('sales.deal_quotes')
                ->where('company_id', $grant->companyId)
                ->where('deal_id', $dealId)
                ->whereNotIn('quote_status', ['accepted', 'rejected', 'canceled', 'expired'])
                ->orderBy('id')
                ->limit(50)
                ->get(['id', 'commerz_quote_id', 'quote_kind', 'quote_status', 'quote_number', 'quote_version'])
                ->map(static fn (object $r): array => [
                    'id' => (string) $r->id,
                    'quote_id' => (string) $r->commerz_quote_id,
                    'kind' => (string) $r->quote_kind,
                    'status' => (string) $r->quote_status,
                    'number' => $r->quote_number !== null ? (string) $r->quote_number : null,
                    'version' => (int) $r->quote_version,
                ])
                ->all();

            foreach ($activeQuotes as $quote) {
                $blockers[] = [
                    'kind' => 'active_quote',
                    'quoteId' => $quote['quote_id'],
                    'status' => $quote['status'],
                ];
            }

            // 4. Open tasks linked to this deal (never auto-accepted; graceful partial if unavailable)
            $openTasks = [];
            try {
                $db->statement('SAVEPOINT f63_close_preview_tasks');
                $taskRows = $db->table('tasks.tasks')
                    ->where('company_id', $grant->companyId)
                    ->where('subject_ref', 'sales.deal:'.$dealId)
                    ->whereNotIn('status', ['done', 'completed', 'canceled', 'archived'])
                    ->orderBy('id')
                    ->limit(50)
                    ->get(['id', 'title', 'status', 'version']);
                $db->statement('RELEASE SAVEPOINT f63_close_preview_tasks');

                foreach ($taskRows as $task) {
                    $item = [
                        'id' => (string) $task->id,
                        'title' => (string) $task->title,
                        'status' => (string) $task->status,
                        'version' => (int) ($task->version ?? 1),
                    ];
                    $openTasks[] = $item;
                    $blockers[] = [
                        'kind' => 'open_task',
                        'taskId' => $item['id'],
                        'status' => $item['status'],
                    ];
                }
            } catch (Throwable) {
                try {
                    $db->statement('ROLLBACK TO SAVEPOINT f63_close_preview_tasks');
                } catch (Throwable) {
                    // ignore if not in transaction
                }
                $partial = true;
            }

            return [
                'dealId' => $dealId,
                'targetStageId' => $targetStageId,
                'currentVersion' => $currentVersion,
                'canClose' => $blockers === [] && !$partial,
                'partial' => $partial,
                'blockers' => $blockers,
                'openTasks' => $openTasks,
                'activeQuotes' => $activeQuotes,
                'openActivities' => $openActivities,
            ];
        });
    }
}
