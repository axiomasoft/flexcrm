<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Application\Lead\Ports\LeadModeRepository;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use Illuminate\Database\Query\Builder;
use LogicException;

final readonly class PgLeadModeRepository implements LeadModeRepository
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function enabled(bool $lock = false): bool
    {
        if ($lock) {
            $this->lock(false);
        }

        return $this->database->connection()->table('crm.crm_settings')->useWritePdo()
            ->where('company_id', $this->company())->where('setting_key', 'crm.lead_mode')->value('setting_value') === 'true';
    }

    public function setEnabled(bool $enabled): void
    {
        $this->lock(true);
        $scope = $this->database->scope();
        $db = $this->database->connection();
        $changed = $db->affectingStatement(<<<'SQL'
            INSERT INTO crm.crm_settings (company_id, setting_key, setting_value, updated_by)
            VALUES (?, 'crm.lead_mode', to_jsonb(?::boolean), ?)
            ON CONFLICT (company_id, setting_key) DO UPDATE
                SET setting_value = EXCLUDED.setting_value, updated_by = EXCLUDED.updated_by,
                    updated_at = GREATEST(clock_timestamp(), crm_settings.updated_at + interval '1 microsecond')
            SQL, [$this->company(), $enabled ? 'true' : 'false', $scope->actorId]);

        if ($changed !== 1) {
            throw new LogicException('The lead-mode setting update was not recorded.');
        }
    }

    public function countOpenLeads(): int
    {
        return $this->openLeads()->count();
    }

    public function openLeadBatch(?string $after = null): array
    {
        return $this->openLeads()->when($after !== null, static fn (Builder $q) => $q->where('id', '>', $after))
            ->orderBy('id')->limit(50)->get(['id', 'version'])
            ->map(static fn (object $row): array => ['id' => (string) $row->id, 'version' => (int) $row->version])->all();
    }

    private function openLeads(): Builder
    {
        return $this->database->connection()->table('crm.crm_leads')->useWritePdo()
            ->where('company_id', $this->company())->where('status', 'open')->whereNull('archived_at');
    }

    private function lock(bool $exclusive): void
    {
        $lock = $exclusive ? 'pg_try_advisory_xact_lock' : 'pg_try_advisory_xact_lock_shared';
        if ($this->database->connection()->scalar(
            "SELECT pg_catalog.$lock(crm.advisory_key('lead_mode', ?::text))", [$this->company()], false,
        ) !== true) {
            throw SalesProblems::fromCode('command_in_progress', 409, 'The lead-mode setting is being processed.', true);
        }
    }

    private function company(): string
    {
        return $this->database->scope()->scopeId ?? throw new LogicException('Lead mode requires a company scope.');
    }
}
