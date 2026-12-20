<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\OutsideDatabaseTransaction;
use Illuminate\Contracts\Container\Container;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Sheets\Projections\PublishCellProjection;
use Vaulter\Sheets\Projections\ReadCellProjection;

final readonly class VaulterSheetProjectionPublisher
{
    public function __construct(
        private Container $container,
        private SheetTenantTransactions $tenant,
        private DatabaseOptions $options,
        private OutsideDatabaseTransaction $transactions,
    ) {}

    public function publish(ScopeContext $scope, string $node, int $generation, int $position): bool
    {
        $this->transactions->assertIdle();
        // Keep the upstream projector, including its outbox consumer ID and head swap.
        // Its individual SQL operations get tenant frames. The calculator runs between frames.
        $connection = new SheetProjectionBuildConnection($scope, $this->tenant,
            publication: $this->container->make(StateMachineSqlGuard::class));
        $database = new VaulterDatabase($this->options, new SheetProjectionDatabaseManager($connection), $this->container);
        $projections = $this->container->make(ReadCellProjection::class, ['database' => $database]);
        $publisher = $this->container->make(PublishCellProjection::class, [
            'database' => $database,
            'projections' => $projections,
        ]);

        return $publisher->publish($node, $generation, $position);
    }
}
