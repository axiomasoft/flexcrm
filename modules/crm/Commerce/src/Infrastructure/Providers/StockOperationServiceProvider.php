<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Commerce\Infrastructure\Providers;
use Illuminate\Support\ServiceProvider; use App\Operations\CrmOperationIntentHandler; use FlexCrm\Modules\Commerce\Infrastructure\Inventory\{StockPostOperationWorker,StockReceiveOperationWorker,StockReverseOperationWorker};
final class StockOperationServiceProvider extends ServiceProvider { public function register():void {$this->app->scoped(StockPostOperationWorker::class);$this->app->scoped(StockReceiveOperationWorker::class);$this->app->scoped(StockReverseOperationWorker::class);$this->app->tag([StockPostOperationWorker::class,StockReceiveOperationWorker::class,StockReverseOperationWorker::class],CrmOperationIntentHandler::class);} }
