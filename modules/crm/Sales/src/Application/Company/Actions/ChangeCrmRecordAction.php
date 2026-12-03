<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Company\Actions;

use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Sales\Application\Company\Services\CrmRecordAccess;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\CrmRecordRepository;
use FlexCrm\Modules\Sales\Contracts\IdempotencyRepository;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use FlexCrm\Modules\Sales\Domain\Duplicate\SearchName;

final readonly class ChangeCrmRecordAction
{
    public function __construct(
        private AccessPipeline $access,
        private CrmRecordAccess $recordAccess,
        private CrmRecordRepository $records,
        private LocalEntityCapPort $quotas,
        private ?IdempotencyRepository $idempotency = null,
    ) {}

    /** @param list<string> $schema
     * @param array<string, mixed> $input
     * @param array{key: string, hash: string}|null $idempotency
     * @return array{record: array<string, mixed>, policy: \FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy}
     */
    public function execute(RecordType $type, string $id, array $schema, array $input, bool $archive = false, ?string $parentId = null, ?array $idempotency = null): array
    {
        $canReplayArchive = $archive && $idempotency !== null && $this->idempotency !== null;
        $current = $this->recordAccess->snapshot($type, $id, includeArchived: $canReplayArchive);
        CrmRecordAccess::assertParent($type, $current, $parentId);
        $facts = $this->recordAccess->facts($type, $current, includeArchived: $canReplayArchive);
        $auth = $this->access->prepare($type->permission($archive ? 'delete' : 'edit'), $schema, input: $input, resource: $facts);
        if ($current['company_id'] !== $auth->companyId) {
            throw CrmRecordAccess::missing();
        }
        $activeArchive = $archive && !isset($current['archived_at']);
        $companyArchive = $activeArchive && $type === RecordType::Company;
        $archiveWithDeals = null;
        if ($companyArchive && $this->access->execute($auth, fn (): bool => $this->records->hasOpenDeals($auth->companyId, $id))) {
            $archiveWithDeals = $this->access->prepare('crm.company.archive_with_deals', [], input: [], resource: $facts);
        }
        $metric = $activeArchive ? $type->quota() : null;
        $cap = $metric === null ? null : $this->quotas->prepare($auth->accountId, 'crm.'.$type->value.'.archive', $metric, $auth->policyEpoch);
        $record = $this->access->execute($auth, function () use ($type, $current, $facts, $input, $archive, $auth, $cap, $metric, $companyArchive, $archiveWithDeals, $idempotency): array {
            $scope = 'crm.'.$type->value.'.'.($archive ? 'archive' : 'update');
            if ($idempotency !== null && $this->idempotency !== null) {
                $replay = $this->idempotency->begin($auth->companyId, $scope, $idempotency['key'], $idempotency['hash']);
                if ($replay !== null) {
                    return $replay['payload']['record'];
                }
            }
            $this->recordAccess->check($type, $current, $facts, lock: true);
            if ($companyArchive && $this->records->hasOpenDeals($auth->companyId, $current['id'])) {
                if ($archiveWithDeals === null) {
                    throw SalesProblems::fromCode('authorization_changed', 409, 'Open deals were added during authorization.', true);
                }
                $this->access->execute($archiveWithDeals, static fn (): null => null);
            }
            if ($cap !== null && $metric !== null) {
                $cap->assertAndIncrement($auth->companyId, $metric, -1);
            }
            $fields = $archive ? ['archived_at' => true] : $input;
            foreach (['name' => RecordType::Company, 'full_name' => RecordType::Contact] as $name => $card) {
                if ($type === $card && isset($fields[$name])) {
                    $fields['normalized_'.$name] = SearchName::normalize($fields[$name]);
                }
            }
            $changed = $this->records->change($type, $auth->companyId, $current['id'], $fields);
            if ($idempotency !== null && $this->idempotency !== null) {
                $this->idempotency->complete($auth->companyId, $scope, $idempotency['key'], $archive ? 204 : 200, ['record' => $changed]);
            }

            return $changed;
        });

        return ['record' => $record, 'policy' => $auth->fields];
    }
}
