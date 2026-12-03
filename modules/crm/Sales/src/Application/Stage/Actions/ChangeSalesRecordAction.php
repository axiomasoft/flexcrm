<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Stage\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesEventPublisher;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesCommandReplay;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesRecordFields;
use FlexCrm\Modules\Sales\Application\Stage\Services\StageTransitioner;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;

final readonly class ChangeSalesRecordAction
{
    public function __construct(
        private ScopedDatabasePort $database,
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private SalesRecordRepository $records,
        private StageTransitioner $stages,
        private SalesCommandReplay $replay,
        private SalesEventPublisher $events,
        private LocalEntityCapPort $quotas,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @param array{key: string, hash: string} $command
     * @return array<string, mixed>
     */
    public function execute(SalesEntity $entity, string $id, int $version, array $input, array $command, bool $archive = false): array
    {
        if (!$archive && ($input === [] || array_diff(array_keys($input), SalesRecordFields::editable($entity)) !== [])) {
            throw SalesProblems::invalidInput();
        }
        $snapshot = $this->database->run(fn (): array => $this->records->find($entity, $id, includeArchived: $archive));
        $permission = 'crm.'.$entity->value.'.'.($archive ? 'delete' : 'edit');
        $auth = $this->access->prepare($permission, SalesRecordFields::readable($entity), input: $input, resource: StageTransitioner::facts($snapshot));
        $cap = $archive && $entity === SalesEntity::Deal
            ? $this->quotas->prepare($auth->accountId, 'crm.deal.archive', 'crm.deals.max', $auth->policyEpoch) : null;

        $change = function () use ($entity, $snapshot, $version, $input, $archive, $auth, $cap): array {
            $record = $this->stages->lockVersion($entity, $snapshot, $version);
            if ($entity === SalesEntity::Deal && array_key_exists('amount_minor', $input)) {
                if ($record['amount_mode'] !== 'manual' || $record['fx_snapshot_locked'] || $record['status'] !== 'open'
                    || $record['base_currency'] !== $record['currency'] || bccomp((string) $record['fx_rate'], '1', 8) !== 0) {
                    throw SalesProblems::fromCode('deal_financials_locked', 409, 'The amount is driven by items, a quote or a locked FX snapshot.');
                }
                $input += ['subtotal_minor' => $input['amount_minor'], 'amount_base_minor' => $input['amount_minor']];
            }
            foreach (['win_probability' => 'probability_is_manual', 'forecast_category' => 'forecast_is_manual'] as $value => $flag) {
                if (array_key_exists($value, $input)) {
                    if ($record['status'] !== 'open') {
                        throw SalesProblems::fromCode('deal_financials_locked', 409, 'The forecast of a closed deal is fixed.');
                    }
                    $input[$flag] = true;
                }
            }
            $cap?->assertAndIncrement($auth->companyId, 'crm.deals.max', -1);
            $current = $this->records->change($entity, $record['id'], $input, $archive);
            $event = 'crm.'.$entity->value.'.'.($archive ? 'archived' : 'updated');
            $this->events->publish($event, $entity->value, $record['id'], (int) $current['version'], []);

            return $archive ? [] : SalesRecordFields::project($entity, $current);
        };
        $record = $this->access->execute($auth, fn (): array => $this->replay->execute($auth->companyId, $permission, $command, $change));

        return $archive ? [] : $this->fields->projectRead($auth->fields, $record);
    }
}
