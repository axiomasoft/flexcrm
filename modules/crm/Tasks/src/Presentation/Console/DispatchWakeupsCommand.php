<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Presentation\Console;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\Tasks\Application\Wakeup\Services\WakeupDispatcher;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\WakeupTenantSelection;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;

final class DispatchWakeupsCommand extends Command
{
    protected $signature = 'tasks:dispatch-wakeups
        {account : Account UUID}
        {company : Admitted bootstrap company UUID}
        {actor : Worker bootstrap actor UUID}
        {role : Active role UUID}
        {role-slug : Active role code}
        {--per-type=20 : Maximum to claim per wakeup type}
        {--lease-seconds=60 : Duration of each lease}';

    protected $description = 'Claim and dispatch one fair wakeup batch for a verified tenant database';

    public function handle(TenantRuntime $runtime, WakeupTenantSelection $selections, OrgTransactionPort $transactions,
        DatabaseManager $database, WakeupDispatcher $dispatcher): int
    {
        $limit = filter_var($this->option('per-type'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $lease = filter_var($this->option('lease-seconds'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 5, 'max_range' => 600]]);
        if ($limit === false || $lease === false) {
            $this->error('Invalid wakeup batch limit or lease duration.');

            return self::INVALID;
        }
        $selection = $selections->resolve((string) $this->argument('account'), [
            'companyId' => (string) $this->argument('company'),
            'companyMode' => ScopeMode::Scoped->value,
            'actorId' => (string) $this->argument('actor'),
            'activeRoleId' => (string) $this->argument('role'),
            'activeRoleSlug' => (string) $this->argument('role-slug'),
            'orgEpoch' => '0',
        ]);
        $counts = $runtime->run($selection, new Purpose('tenant:queue'),
            function () use ($database, $transactions, $dispatcher, $limit, $lease): array {
                $scope = $transactions->run(fn (): ScopeContext => $transactions->scope());

                return $dispatcher->dispatch($database->connection('tenant'), $scope, UuidV7::generate(), $limit, $lease);
            });
        $this->line(json_encode($counts, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
