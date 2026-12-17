<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Tariffler;

use DateTimeImmutable;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Ports\EntitlementEvaluator;
use FlexCrm\Modules\Entitlements\Contracts\EntitlementReader;
use FlexCrm\Modules\Entitlements\Contracts\VerifiedAuthorityGrant;
use FlexCrm\Modules\Entitlements\Domain\EntitlementDecision;
use FlexCrm\Modules\Entitlements\Domain\Limit;
use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use LogicException;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\DecisionBatch;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SubjectRef;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;

final readonly class TarifflerEntitlementReader implements EntitlementEvaluator, EntitlementReader
{
    public function __construct(
        private CentralDatabase $database,
        private DecideAccess $decide,
        private AuthorityContext $authority,
        private TariffCatalog $catalog,
        private AuthorityVerifier $verifier,
    ) {}

    /**
     * @param  list<string>  $featureKeys
     * @return array<string, EntitlementDecision>
     */
    public function decideMany(VerifiedAuthorityGrant $grant, array $featureKeys, ?DateTimeImmutable $effectiveAt = null): array
    {
        if (!$grant instanceof AuthorityGrant) {
            throw new InvalidArgumentException('TarifflerEntitlementReader requires an AuthorityGrant instance.');
        }

        return $this->evaluate($grant, $featureKeys, $effectiveAt);
    }

    /** Evaluate the uncommitted revisions under the host's native policy writer fence. */
    public function decideWithinPolicyMutation(AuthorityGrant $grant, array $featureKeys, DateTimeImmutable $effectiveAt, int $epoch): array
    {
        return $this->evaluate($grant, $featureKeys, $effectiveAt, $epoch);
    }

    private function evaluate(AuthorityGrant $grant, array $featureKeys, ?DateTimeImmutable $effectiveAt, ?int $epoch = null): array
    {
        $db = $this->database->verifiedControlPlane();
        $subject = new SubjectRef(
            new Ref('tariffler', 'space', $grant->spaceId),
            new Ref('flexcrm', 'account', $grant->accountId),
            new Ref('flexcrm', $grant->actorType, $grant->actorId),
        );

        $keys = [];
        foreach ($featureKeys as $key) {
            $canonical = $this->catalog->featureKey($key);
            $keys[] = $canonical;
            $addOn = $this->catalog->addOnFor($canonical);
            if ($addOn !== null) {
                $keys[] = $addOn['key'];
            }
        }

        $batch = $this->authority->withVerifiedGrant($grant, fn (): DecisionBatch => $epoch === null
            ? $this->decide->decideMany($subject, $keys, ['service_context' => $grant->serviceContext, 'effective_at' => $effectiveAt])
            : $this->onMutation($db, $subject, $grant, array_unique($keys), $effectiveAt, $epoch),
        );
        $decisions = [];
        foreach ($featureKeys as $key) {
            $canonical = $this->catalog->featureKey($key);
            $decision = $batch->get($canonical);
            $allowed = $decision?->outcome === DecisionOutcome::Allow;
            $limit = $decision?->limitMinor;
            $addOn = $this->catalog->addOnFor($canonical);
            if ($allowed && $decision->ruleState === RuleState::Limited && $addOn !== null) {
                $extra = $batch->get($addOn['key']);
                if ($extra?->outcome === DecisionOutcome::Allow && $extra->coverageSelector === 'direct'
                    && in_array($extra->ruleState, [RuleState::Limited, RuleState::Unlimited], true)
                    && $db->table('entitlements.trf_assignment_revisions')->useWritePdo()
                        ->where('space_id', $grant->spaceId)->where('id', $extra->assignmentRevisionId)
                        ->where('slot', $addOn['slot'])->exists()
                    && !$this->hasCapOverride($db, $grant, $batch, $decision)) {
                    $limit = Limit::combine($limit, $extra->limitMinor, $addOn['operation']);
                }
            }
            $decisions[$key] = new EntitlementDecision($allowed, $limit, $decision?->reason->value ?? 'no_rule');
        }

        return $decisions;
    }

    private function onMutation(
        PostgresConnection $db, SubjectRef $subject, AuthorityGrant $grant, array $keys, DateTimeImmutable $time, int $epoch,
    ): DecisionBatch {
        if ($db->transactionLevel() === 0) {
            throw new LogicException('An entitlement mutation decision requires a policy transaction.');
        }
        // The public batch starts its own read-only transaction. Use Tariffler's
        // evaluator on this connection so it can see the just-written revisions.
        $anchor = $subject->toAccessQuery($keys[0] ?? '__batch__', $grant->serviceContext, $time);
        $proof = $this->verifier->verify($anchor, DecideAccess::ACTION);
        $decisions = [];
        foreach ($keys as $key) {
            $query = $subject->toAccessQuery($key, $grant->serviceContext, $time);
            $decisions[$key] = $this->decide->onSnapshot($db, $query, $proof, DecideAccess::ACTION, required: true);
        }

        return new DecisionBatch($epoch, $time, $time, $decisions);
    }

    private function hasCapOverride(
        PostgresConnection $db,
        AuthorityGrant $grant,
        DecisionBatch $batch,
        CoverageDecision $decision,
    ): bool {
        // Historical range predicates pin the override check to the same policy epoch and clock as the native batch.
        $query = $db->table('entitlements.trf_overrides as o')->useWritePdo()
            ->join('entitlements.trf_plan_terms as term', static function ($join): void {
                $join->on('term.space_id', '=', 'o.space_id')->on('term.feature_id', '=', 'o.feature_id');
            })
            ->where('o.space_id', $grant->spaceId)->where('o.assignment_id', $decision->assignmentId)
            ->where('term.id', $decision->termId)->whereIn('o.action', ['narrow_limit', 'replace_rule'])
            ->whereRaw('o.valid @> ?::timestamptz AND o.known @> ?::bigint', [
                CatalogStore::timestamp($batch->effectiveAt), $batch->policyEpoch,
            ])
            ->whereRaw('o.target_key = (?::jsonb)::text', [(new Ref('flexcrm', 'account', $grant->accountId))->key()])
            ->whereIn('o.context_key', $grant->serviceContext === null ? [''] : ['', $grant->serviceContext]);

        return $query->exists();
    }
}
