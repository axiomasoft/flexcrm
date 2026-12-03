<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Infrastructure\Repositories;

use ControLLM\Tariffler\AiCreditsMeterDefinition;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use Illuminate\Config\Repository;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class TarifflerMeteringScope
{
    public function __construct(private Repository $config, private MeteringDatabase $database) {}

    public function space(): string
    {
        return UsageStore::uuid($this->config->string('tariffler.space_id'));
    }

    public function source(MeteringScope $scope): Ref
    {
        return new Ref('flexcrm', 'ai', $scope->account.':'.$scope->company);
    }

    public function query(MeteringScope $scope, string $feature = 'monthly_feature'): AccessQuery
    {
        return new AccessQuery(new Ref('tariffler', 'space', $this->space()),
            new Ref('flexcrm', 'service', 'provisioning'), new Ref('flexcrm', 'account', $scope->account),
            $this->config->string('controllm.'.$feature));
    }

    public function meter(): string
    {
        $id = $this->config->get('controllm.meter_id');
        if (!is_string($id) || !$this->database->connection()->table('entitlements.trf_meters')->useWritePdo()
            ->where('space_id', $this->space())->where('id', UsageStore::uuid($id))
            ->where('handler_id', AiCreditsMeterDefinition::METER_ID)
            ->where('scale', AiCreditsMeterDefinition::SCALE)->where('unit', 'credit')->exists()) {
            throw AiMeteringProblems::unavailable();
        }

        return $id;
    }

    public function allowsConsent(MeteringScope $scope, ?string $id): bool
    {
        return $id !== null && ($this->config->array('controllm.overdraft_consents')[$scope->account] ?? null) === $id;
    }
}
