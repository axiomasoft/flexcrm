<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Sales\Application\Health\Ports\AccountHealthRepository;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Health\HealthScores;
use FlexCrm\Modules\Organization\Contracts\SignedSnapshotVerifier;
use Illuminate\Database\ConnectionInterface;
use Throwable;

final readonly class PgAccountHealthRepository implements AccountHealthRepository
{
    public function __construct(private SignedSnapshotVerifier $verifier) {}

    public function isFeatureEnabled(ConnectionInterface $db, string $accountId, string $featureKey): bool
    {
        $row = $db->selectOne(<<<'SQL'
            SELECT payload_jcs, key_id, ed25519_sig
            FROM org.org_entitlement_cache
            WHERE id = 1 AND account_id = ?
            SQL, [$accountId], false);
        if ($row === null || !is_string($row->payload_jcs ?? null)
            || !is_string($row->ed25519_sig ?? null) || !is_string($row->key_id ?? null)) {
            throw new WireError('entitlement_unverifiable', 403, 'The entitlement snapshot could not be verified.');
        }

        $claims = $this->verifier->verify($accountId, $row->payload_jcs, $row->ed25519_sig, $row->key_id);
        if (!is_string($claims->issued_at ?? null) || !is_string($claims->expires_at ?? null)) {
            throw new WireError('entitlement_unverifiable', 403, 'The entitlement snapshot could not be verified.');
        }
        try {
            $issued = new DateTimeImmutable($claims->issued_at);
            $expires = new DateTimeImmutable($claims->expires_at);
        } catch (Throwable) {
            throw new WireError('entitlement_unverifiable', 403, 'The entitlement snapshot could not be verified.');
        }
        $now = new DateTimeImmutable();
        if ($issued > $now || $expires <= $now) {
            throw new WireError('entitlement_stale', 503, 'The entitlement snapshot has expired.', true);
        }

        return ($claims->features->{$featureKey} ?? false) === true;
    }

    public function find(ConnectionInterface $db, string $company, string $record): ?array
    {
        $row = $db->selectOne(<<<'SQL'
            SELECT crm_company_id, computed_score, engagement_score, pipeline_velocity_score, service_friction_score,
                commercial_payment_score, effective_score, effective_band, active_override_id, computed_at
            FROM crm.crm_account_health WHERE company_id = ? AND crm_company_id = ?
            SQL, [$company, $record], false);

        return $row === null ? null : (array) $row;
    }

    public function refresh(ConnectionInterface $db, string $company, string $record, HealthScores $scores): void
    {
        if (!$this->lockCompany($db, $company, $record)) {
            return;
        }
        $db->statement(<<<'SQL'
            INSERT INTO crm.crm_account_health (
                company_id, crm_company_id, computed_score, engagement_score, pipeline_velocity_score,
                service_friction_score, commercial_payment_score, effective_score, effective_band, computed_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'watch', pg_catalog.statement_timestamp())
            ON CONFLICT (company_id, crm_company_id) DO UPDATE SET
                computed_score = EXCLUDED.computed_score, engagement_score = EXCLUDED.engagement_score,
                pipeline_velocity_score = EXCLUDED.pipeline_velocity_score, service_friction_score = EXCLUDED.service_friction_score,
                commercial_payment_score = EXCLUDED.commercial_payment_score, computed_at = EXCLUDED.computed_at
            SQL, [
                $company, $record, $scores->score(), $scores->engagement, $scores->velocity, $scores->friction,
                $scores->payment, $scores->score(),
            ]);
        $this->applyActiveOverride($db, $company, $record);
    }

    public function createOverride(ConnectionInterface $db, string $company, string $record, string $actor, ?int $score, ?string $band, string $reason, DateTimeImmutable $expiresAt): string
    {
        if (!$this->lockCompany($db, $company, $record)) {
            throw SalesProblems::fromCode('resource_not_found', 404, 'The CRM company was not found.');
        }
        $row = $db->selectOne(<<<'SQL'
            INSERT INTO crm.crm_health_overrides (
                company_id, crm_company_id, override_score, override_band, reason, author_id, expires_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id
            SQL, [$company, $record, $score, $band, $reason, $actor, $expiresAt->format('Y-m-d\TH:i:s.uP')], false);
        $this->applyActiveOverride($db, $company, $record);

        return $row->id ?? throw new \LogicException('The health override was not persisted.');
    }

    public function expireOverrides(ConnectionInterface $db, string $company, string $record): void
    {
        if ($this->lockCompany($db, $company, $record)) {
            $this->applyActiveOverride($db, $company, $record);
        }
    }

    private function lockCompany(ConnectionInterface $db, string $company, string $record): bool
    {
        return $db->selectOne(<<<'SQL'
            SELECT 1 FROM crm.crm_companies WHERE company_id = ? AND id = ? AND archived_at IS NULL FOR UPDATE
            SQL, [$company, $record], false) !== null;
    }

    private function applyActiveOverride(ConnectionInterface $db, string $company, string $record): void
    {
        $db->update(<<<'SQL'
            WITH effective AS (
                SELECT h.company_id, h.crm_company_id, coalesce(o.override_score, h.computed_score) AS score,
                    o.override_band AS band, o.id
                FROM crm.crm_account_health h LEFT JOIN LATERAL (
                    SELECT override_score, override_band, id FROM crm.crm_health_overrides o
                    WHERE o.company_id = h.company_id AND o.crm_company_id = h.crm_company_id
                        AND o.revoked_at IS NULL AND o.expires_at > pg_catalog.statement_timestamp()
                    ORDER BY o.created_at DESC, o.id DESC LIMIT 1
                ) o ON true WHERE h.company_id = ? AND h.crm_company_id = ?
            )
            UPDATE crm.crm_account_health h SET active_override_id = e.id, effective_score = e.score,
                effective_band = coalesce(e.band, CASE WHEN e.score >= 75 THEN 'healthy' WHEN e.score >= 50 THEN 'watch' ELSE 'at_risk' END)
            FROM effective e WHERE h.company_id = e.company_id AND h.crm_company_id = e.crm_company_id
            SQL, [$company, $record]);
    }
}
