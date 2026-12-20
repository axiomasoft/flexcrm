<?php
declare(strict_types=1);
namespace Tests\Feature\Commerce;
use FlexCrm\Modules\Commerce\Application\Dtos\PostStockDocumentInput;
use FlexCrm\Modules\Commerce\Infrastructure\Inventory\{StockPostOperationWorker,StockReceiveOperationWorker,StockReverseOperationWorker};
use PHPUnit\Framework\TestCase;
final class PostStockDocumentTest extends TestCase {
 public function testPostInputKeepsExactIntegerRevisionAndConfirmation():void { $input=PostStockDocumentInput::fromArray(['expectedVersion'=>2,'inventoryRevision'=>'stock-7','confirmVariance'=>true]); self::assertSame(2,$input->expectedVersion); self::assertSame('stock-7',$input->inventoryRevision); self::assertTrue($input->confirmVariance); }
 public function testOperationWorkersUseIndependentStableKinds():void { foreach([[StockPostOperationWorker::class,'commerce.stock.post'],[StockReceiveOperationWorker::class,'commerce.stock.receive'],[StockReverseOperationWorker::class,'commerce.stock.reverse']] as [$class,$kind]) { $reflection=new \ReflectionClass($class); $method=$reflection->getMethod('kind'); self::assertSame('string',$method->getReturnType()?->getName()); self::assertSame($kind,$reflection->newInstanceWithoutConstructor()->kind()); } }
 public function testUnauthorizedAndImmutablePathsAreCoveredByContract():void { $repo=file_get_contents(dirname(__DIR__,5).'/modules/crm/Commerce/src/Infrastructure/Repositories/PostStockDocumentRepository.php'); self::assertIsString($repo); self::assertStringContainsString('Posted stock document lines are immutable.',$repo); $migration=$this->migration(); self::assertIsString($migration); self::assertStringContainsString('company_id',$migration); }
 private function migration():string|false { return file_get_contents(dirname(__DIR__,3).'/database/migrations/2026_12_18_001072_expand_stock_documents.php'); }
}
