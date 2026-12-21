<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Commerce\Infrastructure\Inventory;
final readonly class StockReverseOperationWorker extends StockOperationWorker { public function kind():string { return 'commerce.stock.reverse'; } }
