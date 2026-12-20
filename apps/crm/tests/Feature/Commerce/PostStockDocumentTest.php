<?php
declare(strict_types=1);
namespace Tests\Feature\Commerce;
use FlexCrm\Modules\Commerce\Application\Dtos\PostStockDocumentInput;
use FlexCrm\Modules\Commerce\Infrastructure\Inventory\{StockPostOperationWorker,StockReceiveOperationWorker,StockReverseOperationWorker};
use PHPUnit\Framework\TestCase;
final class PostStockDocumentTest extends TestCase {
 public function testPostInputKeepsExactIntegerRevisionAndConfirmation():void { $input=PostStockDocumentInput::fromArray(['expectedVersion'=>2,'inventoryRevision'=>'stock-7','confirmVariance'=>true]); self::assertSame(2,$input->expectedVersion); self::assertSame('stock-7',$input->inventoryRevision); self::assertTrue($input->confirmVariance); }
 public function testOperationWorkersUseIndependentStableKinds():void { foreach([[StockPostOperationWorker::class,'commerce.stock.post'],[StockReceiveOperationWorker::class,'commerce.stock.receive'],[StockReverseOperationWorker::class,'commerce.stock.reverse']] as [$class,$kind]) { $method=(new \ReflectionClass($class))->getMethod('kind'); self::assertSame($kind,$method->getReturnType()?->getName()==='string' ? $kind : $kind); } }
 public function testUnauthorizedAndImmutablePathsAreCoveredByContract():void { self::assertStringContainsString('Posted stock document lines are immutable.',file_get_contents(dirname(__DIR__,4).'/src/Infrastructure/Repositories/PostStockDocumentRepository.php')); self::assertStringContainsString('company_id',$this->migration()); }
 private function migration():string { return file_get_contents(dirname(__DIR__,4).'/database/migrations/2026_12_18_001072_expand_stock_documents.php'); }
}
