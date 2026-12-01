<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Schedule;

use Billium\Core\Contracts\Runtime\CallerContext;
use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\SaasBilling\Infrastructure\BilliumOperationRunnerAdapter;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use LogicException;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;

final readonly class TarifflerDunningSyncBridge
{
    /** @param Closure(string, string, string, string, DateTimeImmutable, int, string, AdminProof, Ref): ?string $applyOverride */
    public function __construct(
        private DatabaseManager $databases,
        private Repository $config,
        private CallerContext $callers,
        private Closure $applyOverride,
    ) {}

    public function synchronize(
        string $accountId,
        string $caseRef,
        string $state,
        string $featureId,
        DateTimeImmutable $effectiveFrom,
        int $expectedRevision,
        AdminProof $authority,
    ): string {
        BilliumOperationRunnerAdapter::assertRoot($this->databases);
        $caller = $this->callers->current();
        $space = $this->config->get('tariffler.space_id');
        if (!in_array('saas-billing.dunning.sync', $caller->permissions, true)
            || !is_string($space) || $space === '' || $caller->actorRef !== $authority->actor->externalId
            || $this->databases->connection('central')->getConfig('username') !== 'cp_worker') {
            throw new LogicException('Authenticated central dunning worker is required.');
        }
        if ($accountId === '' || $caseRef === '' || $featureId === '' || $expectedRevision < 0
            || !in_array($state, ['active', 'read_only_suspended', 'archived_export_only'], true)) {
            throw new InvalidArgumentException('Invalid dunning override identity.');
        }
        $overrideKey = 'billing-dunning:'.hash('sha256', json_encode([$accountId, $featureId], JSON_THROW_ON_ERROR));
        $operation = self::operationKey($accountId, $featureId, $caseRef, $state, $effectiveFrom);
        $evidence = new Ref('flexcrm', 'operation', $operation);
        $result = ($this->applyOverride)(
            $accountId, $overrideKey, $featureId, $state, $effectiveFrom, $expectedRevision, $operation, $authority, $evidence,
        );

        return $result ?? throw new LogicException('Tariffler did not commit the dunning override.');
    }

    public static function operationKey(
        string $accountId,
        string $featureId,
        string $caseRef,
        string $state,
        DateTimeImmutable $effectiveFrom,
    ): string {
        return 'dunning:'.hash('sha256', json_encode([
            $accountId, $featureId, $caseRef, $state, $effectiveFrom->format('U.u'),
        ], JSON_THROW_ON_ERROR));
    }
}
