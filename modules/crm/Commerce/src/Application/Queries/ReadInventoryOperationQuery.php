<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Commerce\Application\Queries;
use App\Operations\CrmOperationIntentRepository;
use FlexCrm\Modules\Commerce\Application\Actions\ReconcileStockOrderAction;
use FlexCrm\Modules\Commerce\Infrastructure\Inventory\{StockPostOperationWorker,StockReceiveOperationWorker,StockReverseOperationWorker};
final readonly class ReadInventoryOperationQuery {
 public function __construct(private CrmOperationIntentRepository $intents,private StockPostOperationWorker $post,private StockReceiveOperationWorker $receive,private StockReverseOperationWorker $reverse,private ?ReconcileStockOrderAction $orderInventory=null) {}
 public function execute(string $operationId):?array {
  $workers=[$this->post,$this->receive,$this->reverse];
  if($this->orderInventory!==null){$workers[]=$this->orderInventory;}
  foreach($workers as $worker){$row=$this->intents->read($worker,$operationId);if($row!==null)return $row;}
  return null;
 }
}
