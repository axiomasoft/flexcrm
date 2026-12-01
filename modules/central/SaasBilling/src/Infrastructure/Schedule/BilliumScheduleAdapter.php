<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Schedule;

use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Documents\Contracts\DocumentCorrectionService;
use Billium\Documents\Data\IssueDocumentCreditNote;
use Billium\Documents\Data\IssuePositiveDocumentCorrection;
use Billium\Ledger\Contracts\Ledger;
use Billium\Ledger\Data\Obligations\AdjustObligation;
use Billium\Schedule\Contracts\OccurrenceService;
use Billium\Schedule\Contracts\ScheduleQueries;
use Billium\Schedule\Data\Commands\ApplyScheduleRevision;
use Billium\Schedule\Data\Commands\MaterializeNext;
use Billium\Schedule\Enums\OccurrenceState;
use Brick\Math\BigInteger;
use DateTimeImmutable;
use FlexCrm\Modules\SaasBilling\Contracts\RlsContextScopePort;
use FlexCrm\Modules\SaasBilling\Contracts\SubscriptionSchedulePort;
use FlexCrm\Modules\SaasBilling\Infrastructure\BilliumOperationRunnerAdapter;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use LogicException;

final readonly class BilliumScheduleAdapter implements SubscriptionSchedulePort
{
    public function __construct(
        private DatabaseManager $databases,
        private CallerContext $callers,
        private ScheduleQueries $queries,
        private OccurrenceService $occurrences,
        private RlsContextScopePort $rls,
        private Ledger $ledger,
        private DocumentCorrectionService $documents,
    ) {}

    public function materializeDue(DateTimeImmutable $asOf): int
    {
        BilliumOperationRunnerAdapter::assertRoot($this->databases);
        $caller = $this->callers->current();
        $cursor = null;
        $committed = 0;
        do {
            $batch = $this->queries->dueSchedules($caller->sellerRef, $asOf, 100, $cursor);
            foreach ($batch->schedules as $row) {
                $key = hash('sha256', json_encode([
                    $caller->installationRef, $caller->sellerRef, $caller->environment, $row['schedule_ref'],
                    $row['row_version'], $row['cancel_generation'], $asOf->format('U.u'),
                ], JSON_THROW_ON_ERROR));
                $this->occurrences->materializeNext(new MaterializeNext(
                    $caller->sellerRef, $caller->environment, $row['schedule_ref'],
                    $row['row_version'], $row['cancel_generation'], $asOf, $key,
                ));
                $committed++;
            }
            $cursor = $batch->cursor;
        } while ($cursor !== null);

        return $committed;
    }

    public function currentPeriodEnd(string $scheduleRef, string $occurrenceRef, DateTimeImmutable $asOf): DateTimeImmutable
    {
        $caller = $this->callers->current();
        $belongs = $this->rls->read($caller->installationRef, $caller->sellerRef, $caller->environment, null,
            static fn (Connection $db): bool => $db->table('billing.billium_schedule_billing_occurrence as occurrence')->useWritePdo()
                ->join('billing.billium_schedule_billing_schedule as schedule', 'schedule.id', '=', 'occurrence.schedule_id')
                ->where([
                    'occurrence.seller_ref' => $caller->sellerRef, 'occurrence.environment' => $caller->environment,
                    'schedule.schedule_ref' => $scheduleRef, 'occurrence.occurrence_ref' => $occurrenceRef,
                ])->exists());
        $occurrence = $belongs ? $this->queries->occurrence($occurrenceRef) : null;
        if ($occurrence === null || $occurrence->periodStart > $asOf || $occurrence->periodEnd <= $asOf
            || in_array($occurrence->state, [OccurrenceState::Cancelled, OccurrenceState::Superseded], true)) {
            throw new LogicException('A voluntary downgrade requires an active current Billium period.');
        }

        return $occurrence->periodEnd;
    }

    public function applyRevision(string $scheduleRef, object $approvedRevision, string $componentKind, DateTimeImmutable $effectiveAt): array
    {
        BilliumOperationRunnerAdapter::assertRoot($this->databases);
        $timing = match ($componentKind) {
            'metered_overage' => 'arrears',
            'base_plan', 'vertical' => 'advance',
            default => throw new InvalidArgumentException('Unknown SaaS subscription component.'),
        };
        if (!$approvedRevision instanceof ApplyScheduleRevision || $approvedRevision->scheduleRef !== $scheduleRef
            || $approvedRevision->effectiveFrom != $effectiveAt
            || $approvedRevision->terms->policy->chargeTiming !== $timing
            || $approvedRevision->terms->anchorPolicy !== 'preserve' || $approvedRevision->terms->action !== 'apply') {
            throw new InvalidArgumentException('The approved schedule revision does not match the SaaS boundary or charge timing.');
        }

        return $this->occurrences->applyScheduleRevision($approvedRevision)->body();
    }

    public function applyOverdraftAdjustment(string $route, int $deltaMinor, object $approvedCommand): array
    {
        BilliumOperationRunnerAdapter::assertRoot($this->databases);
        if (in_array($route, ['amend_draft', 'roll_forward'], true) && $approvedCommand instanceof AdjustObligation
            && $approvedCommand->money->minor === $deltaMinor && $approvedCommand->money->currency->code === 'RUB') {
            return $this->ledger->adjustObligation($approvedCommand)->orThrow()->body;
        }
        if ($route === 'ukd' && $approvedCommand instanceof IssueDocumentCreditNote && $deltaMinor < 0
            && $approvedCommand->issueLegalDocument && $this->creditTotal($approvedCommand)->isEqualTo(BigInteger::of($deltaMinor)->abs())) {
            return $this->documents->issueCreditNote($approvedCommand)->orThrow()->body;
        }
        if ($route === 'ukd' && $approvedCommand instanceof IssuePositiveDocumentCorrection
            && $approvedCommand->currency === 'RUB' && $deltaMinor > 0 && $approvedCommand->issueLegalDocument
            && BigInteger::of($approvedCommand->deltaNetMinor)->plus($approvedCommand->deltaTaxMinor)->isEqualTo($deltaMinor)) {
            return $this->documents->issuePositiveCorrection($approvedCommand)->orThrow()->body;
        }

        throw new InvalidArgumentException('The approved Billium command does not match the overdraft adjustment.');
    }

    private function creditTotal(IssueDocumentCreditNote $command): BigInteger
    {
        $total = BigInteger::zero();
        foreach ($command->lines as $line) {
            $total = $total->plus($line->requestedGrossMinor);
        }

        return $total;
    }
}
