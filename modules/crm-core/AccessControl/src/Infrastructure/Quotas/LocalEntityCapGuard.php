<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Quotas;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\PreparedEntityCap;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use LogicException;
use Ramsey\Uuid\UuidInterface;

final readonly class LocalEntityCapGuard implements PreparedEntityCap
{
    private const array METRICS = [
        'crm.deals.max' => 'crm.deals.active',
        'crm.contacts.max' => 'crm.contacts.active',
        'crm.pipelines.max' => 'crm.pipelines.active',
        'org.departments.max' => 'org.departments.active',
        'tasks.templates.max' => 'tasks.templates.active',
        'soc.groups_max' => 'soc.groups.active',
        'calendar.max_sync_connections' => 'calendar.sync_connections.active',
        'mkg.senders_max' => 'mkg.senders.active',
        'attendance.work_schedules.max' => 'attendance.work_schedules.active',
    ];

    private function __construct(
        private ScopedDatabasePort $database,
        private string $account,
        private string $operation,
        private string $metric,
        private ?string $limit,
    ) {}

    public static function prepare(
        ScopedDatabasePort $database,
        TariffGatePort $tariffs,
        string $account,
        string $operation,
        string $metric,
        int $minimumEpoch = 1,
    ): self {
        if ($database->isActive()) {
            throw new LogicException('Local quota policy must be read before the tenant transaction.');
        }
        if (!isset(self::METRICS[$metric]) || preg_match(WireContext::UUID_V7, $account) !== 1
            || preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+\z/', $operation) !== 1) {
            throw new InvalidArgumentException('Invalid local quota operation.');
        }
        $limit = $tariffs->limitFor($account, $metric, minimumEpoch: $minimumEpoch, localEntityCap: true);
        if ($limit !== null && preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $limit) !== 1) {
            throw new WireError('entitlement_unverifiable', 403, 'The local entity limit is not an exact integer.');
        }

        return new self($database, $account, $operation, $metric, $limit);
    }

    public function assertAndIncrement(UuidInterface|string $companyId, string $metricKey, int $delta = 1): void
    {
        if (!$this->database->isActive()) {
            throw new LogicException('Quota consumption must share the entity mutation transaction.');
        }
        $scope = $this->database->scope();
        $company = $companyId instanceof UuidInterface ? $companyId->toString() : $companyId;
        if ($scope->accountId !== $this->account || $scope->scopeId !== $company
            || !in_array($company, $scope->visibleScopeIds, true) || $metricKey !== $this->metric || $delta === 0) {
            throw new WireError('tenant_scope_mismatch', 403, 'The quota command does not match the verified tenant scope.');
        }
        try {
            $row = $this->database->connection()->selectOne(
                'SELECT access.consume_entity_quota_v1(?::text, ?::text, ?::numeric(38,0), ?::numeric(38,0)) AS quota_count',
                [$this->operation, self::METRICS[$metricKey], (string) $delta, $this->limit],
                useReadPdo: false,
            );
            $count = $row->quota_count ?? null;
            if ((!is_int($count) && !is_string($count)) || preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', (string) $count) !== 1) {
                throw new WireError('quota_counter_unavailable', 503, 'The local quota counter could not be verified.', true);
            }
        } catch (QueryException $error) {
            $state = $error->errorInfo[0] ?? null;
            if ($state === '55P03') {
                throw new WireError('command_in_progress', 409, 'A quota command is already in progress.', true, 1);
            }
            if ($state === 'P0001' && preg_match('/\bquota_exceeded\b/', $error->errorInfo[2] ?? '') === 1) {
                throw new WireError('quota_exceeded', 402, 'The local entity cap would be exceeded.');
            }
            throw $error;
        }
    }
}
