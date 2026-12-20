<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Commerce\Application\Queries;
use App\Operations\CrmOperationIntentRepository;
use FlexCrm\Modules\Commerce\Infrastructure\Inventory\{StockPostOperationWorker,StockReceiveOperationWorker,StockReverseOperationWorker};
final readonly class ReadInventoryOperationQuery {
 public function __construct(private CrmOperationIntentRepository $intents,private StockPostOperationWorker $post,private StockReceiveOperationWorker $receive,private StockReverseOperationWorker $reverse) {}
 public function execute(string $operationId):?array {foreach([$this->post,$this->receive,$this->reverse] as $worker){$row=$this->intents->read($worker,$operationId);if($row!==null)return $row;}return null;}
}
