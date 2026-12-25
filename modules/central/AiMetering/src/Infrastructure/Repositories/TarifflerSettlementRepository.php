<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Infrastructure\Repositories;

use Brick\Math\BigInteger;
use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditSettlement;
use FlexCrm\Modules\AiMetering\Application\Ports\TarifflerAuthority;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use Illuminate\Database\PostgresConnection;
use stdClass;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Storage\UsageStore;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Quotas\Usage\SettleUsage;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Storage\QuotaStore;

final readonly class TarifflerSettlementRepository implements CreditSettlement
{
    public function __construct(
        private MeteringDatabase $database,
        private TarifflerMeteringScope $scopes,
        private TarifflerAuthority $authority,
        private AuthorityVerifier $verifier,
        private UsageStore $usage,
        private SettleUsage $settle,
        private CorrectUsage $correct,
        private CommandJournal $journal,
        private QuotaStore $quotas,
    ) {}

    public function assertOverdraftEligible(MeteringScope $scope, stdClass $row): void
    {
        $snapshot = $this->usage->snapshot($this->database->connection(), $row);
        $this->assertOverdraftSnapshot($scope, $snapshot);
    }

    public function prepareCapture(MeteringScope $scope, stdClass $row, stdClass $intent, bool $overdraft): Closure
    {
        $db = $this->database->connection();
        $snapshot = $this->usage->snapshot($db, $row);
        if ($overdraft) {
            $this->assertOverdraftSnapshot($scope, $snapshot);
        }
        $fact = $this->fact($scope, $row, $snapshot, $intent);
        $query = $this->scopes->query($scope);
        $id = CommandIdentity::fromPayload($query->space, $fact->source, SettleUsage::SETTLE, $intent->external_effect_key,
            SettleUsage::settleInput($query, $row->id, $fact));
        $prepared = $this->authority->runCommand($scope, $id,
            fn (CommandIdentity $id) => $this->settle->prepareCommit($id, $query, $row->id, $fact));

        return function () use ($prepared): array {
            $db = $this->database->connection();
            if ($db->transactionLevel() < 1) {
                throw AiMeteringProblems::unavailable();
            }

            return $this->confirmed($this->settle->executePreparedCommit($db, $prepared));
        };
    }

    public function prepareRefund(MeteringScope $scope, stdClass $row, stdClass $intent): Closure
    {
        $db = $this->database->connection();
        $snapshot = $this->usage->snapshot($db, $row);
        $fact = $this->fact($scope, $row, $snapshot, $intent, revision: 2);
        $query = $this->scopes->query($scope);
        $reason = new Ref('flexcrm', 'ai_credit_refund', $intent->external_effect_key);
        $input = CorrectUsage::input($query, $fact, $reason);
        $id = CommandIdentity::fromPayload($query->space, $fact->source, CorrectUsage::ACTION, $intent->external_effect_key, $input);
        $proof = $this->authority->runCommand($scope, $id,
            fn (CommandIdentity $id) => $this->usage->authorizeRevision($this->verifier, $id, $query, $id->kind, $input));
        if (!$proof instanceof AuthorityProof) {
            throw AiMeteringProblems::unavailable();
        }

        return function () use ($row, $id, $query, $fact, $reason, $proof): array {
            $db = $this->database->connection();
            if ($db->transactionLevel() < 1) {
                throw AiMeteringProblems::unavailable();
            }

            $receipt = $this->journal->runInTransaction($db, $id, function (PostgresConnection $tx) use (
                $row, $id, $query, $fact, $reason, $proof,
            ): CommandEffect {
                $space = $this->scopes->space();
                $this->quotas->policyEpoch($tx, $space, lock: true);
                if ($this->usage->checkProof($tx, $id, $query, $proof, lock: true) !== null) {
                    throw AiMeteringProblems::unavailable();
                }

                // The grant freeze and replacement procedures lock the same pool and grant rows.
                $this->usage->lockReservationWindows($tx, $space, $row->id, exclusive: true);
                $locked = $this->usage->reservation($tx, $space, $row->id, lock: true) ?? throw AiMeteringProblems::unavailable();
                $snapshot = $this->usage->snapshot($tx, $locked);
                $this->usage->lockFact($tx, $space, $fact->source, $fact->factId);
                $parts = $this->usage->parts($tx, $space, $row->id);
                $resources = $this->usage->lockParts($tx, $space, $parts, UsageStore::snapshotBindingWindows($snapshot));
                $grants = array_keys($resources['grants']);
                if ($tx->table('entitlements.trf_grant_freezes')->useWritePdo()
                    ->where('space_id', $space)
                    ->where(fn ($query) => $query->whereIn('effective_grant_id', $grants)->orWhereIn('grant_id', $grants))
                    ->where('state', 'frozen')->exists()) {
                    throw AiMeteringProblems::creditGrantFrozen();
                }

                $result = $this->correct->correctLocked($tx, $space, $query, $fact, $reason);
                if ($this->usage->checkProof($tx, $id, $query, $proof) !== null) {
                    throw AiMeteringProblems::unavailable();
                }

                return $result;
            });

            return $this->confirmed(new AllocationResult($receipt));
        };
    }

    private function assertOverdraftSnapshot(MeteringScope $scope, stdClass $snapshot): void
    {
        if ($snapshot->billable_max === '0' || !$this->scopes->allowsConsent($scope, $snapshot->consent->id ?? null)) {
            throw AiMeteringProblems::exhausted();
        }
    }

    private function fact(MeteringScope $scope, stdClass $row, stdClass $snapshot, stdClass $intent, int $revision = 1): UsageFact
    {
        $recorded = new DateTimeImmutable($snapshot->effective_at);
        $start = $recorded;
        foreach ($snapshot->windows as $window) {
            $start = max($start, new DateTimeImmutable($window->starts_at));
        }
        $data = $intent->request;

        return new UsageFact(
            source: $this->scopes->source($scope), factId: 'ai-metering/'.$row->id, attempt: $row->dispatch_attempt,
            meter: $snapshot->meter->id, unit: 'credit', quantity: $intent->pending_credits_minor,
            from: $start, until: $start->modify('+1 microsecond'),
            evidence: new Ref('flexcrm', 'ai_usage_receipt', $data['receipt_sha256']),
            breakdown: $data['breakdown'], workRef: $row->work_ref, revision: $revision,
            predecessorDigest: $data['predecessor_digest'] ?? null, snapshotId: $snapshot->id,
        );
    }

    /** @return array{credits: string, digest: string} */
    private function confirmed(AllocationResult $result): array
    {
        if ($result->command->resultCode === CommandResultCode::IdempotencyConflict) {
            throw AiMeteringProblems::conflict();
        }
        if ($result->command->resultCode !== CommandResultCode::Succeeded || $result->unresolved !== '0'
            || $result->digest === null || $result->included === null || $result->billable === null) {
            throw AiMeteringProblems::unavailable();
        }

        return ['credits' => (string) BigInteger::of($result->included)->plus($result->billable), 'digest' => $result->digest];
    }
}
