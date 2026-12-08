<?php

declare(strict_types=1);

namespace App\Operations;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexCrm\Modules\Sales\Infrastructure\Consumers\CrmTenantSelection;
use FlexCrm\Modules\Workflows\Infrastructure\Outbox\EntityUpdateConsumer;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;

final class ConsumeEntityUpdatesCommand extends Command
{
    protected $signature = 'crm:consume-entity-updates {account} {company} {actor} {role} {role-slug}';

    protected $description = 'Deliver a fenced batch of CRM entity updates to Workflows';

    public function handle(TenantRuntime $runtime, CrmTenantSelection $selections, Container $app, FencedConsumer $fenced): int
    {
        $selection = $selections->resolve((string) $this->argument('account'), [
            'companyId' => (string) $this->argument('company'), 'companyMode' => ScopeMode::Scoped->value,
            'actorId' => (string) $this->argument('actor'), 'activeRoleId' => (string) $this->argument('role'),
            'activeRoleSlug' => (string) $this->argument('role-slug'), 'orgEpoch' => '0',
        ]);

        return $runtime->run($selection, new Purpose('tenant:queue'), function () use ($app, $fenced): int {
            $result = $app->make(EntityUpdateConsumer::NAME)->consume($fenced, UuidV7::generate());
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));

            return $result->failedCount + $result->deadLetteredCount === 0 ? self::SUCCESS : self::FAILURE;
        });
    }
}
