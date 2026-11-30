<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Tariffler;

use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Contracts\EntitlementReader;
use FlexCrm\Modules\Entitlements\Domain\EntitlementDecision;
use FlexCrm\Modules\Entitlements\Domain\Limit;
use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Illuminate\Database\PostgresConnection;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\DecisionBatch;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SubjectRef;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;

final readonly class TarifflerEntitlementReader implements EntitlementReader
{
    public function __construct(
        private CentralDatabase $database,
        private DecideAccess $decide,
        private AuthorityContext $authority,
        private TariffCatalog $catalog,
    ) {}

    public function decideMany(AuthorityGrant $grant, array $featureKeys): array
    {
        $db = $this->database->verified();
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

        $batch = $this->authority->withVerifiedGrant($grant, fn (): DecisionBatch =>
            $this->decide->decideMany($subject, $keys, ['service_context' => $grant->serviceContext]),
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
