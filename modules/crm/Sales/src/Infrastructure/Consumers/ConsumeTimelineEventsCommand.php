<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Consumers;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Sales\Application\Wakeups\Ports\RelationsSweepPort;
use FlexCrm\Modules\Sales\Contracts\TimelineWriterPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransactionPort;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;

final class ConsumeTimelineEventsCommand extends Command
{
    protected $signature = 'crm:consume-timeline-events {account} {company} {actor} {role} {role-slug}';

    protected $description = 'Consume one fenced CRM timeline delivery batch for a verified tenant';

    public function handle(
        TenantRuntime $runtime, CrmTenantSelection $selections, OrgTransactionPort $transactions,
        DatabaseManager $database, TenantSqlGuard $guard, TimelineWriterPort $writer, FencedConsumer $consumer, RelationsSweepPort $entities,
    ): int {
        $selection = $selections->resolve((string) $this->argument('account'), [
            'companyId' => (string) $this->argument('company'),
            'companyMode' => ScopeMode::Scoped->value,
            'actorId' => (string) $this->argument('actor'),
            'activeRoleId' => (string) $this->argument('role'),
            'activeRoleSlug' => (string) $this->argument('role-slug'),
            'orgEpoch' => '0',
        ]);

        return $runtime->run($selection, new Purpose('tenant:queue'), function () use ($transactions, $database, $guard, $writer, $consumer, $entities): int {
            $scope = $transactions->run(fn (): ScopeContext => $transactions->scope());
            $db = $database->connection('tenant');
            $handler = new TimelineEventConsumer($db, $scope, $guard, $writer, $entities);
            $result = $consumer->consumeBatch($db, $handler, UuidV7::generate());
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        });
    }
}
