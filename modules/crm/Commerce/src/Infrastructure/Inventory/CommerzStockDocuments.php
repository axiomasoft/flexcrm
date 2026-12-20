<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Commerce\Infrastructure\Inventory;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\PostStockDocumentRepository;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
final readonly class CommerzStockDocuments {
 public function __construct(private PostStockDocumentRepository $documents) {}
 public function read(string $id):array{return $this->documents->find($id);}
 /** Apply one immutable document using exact integer units and a stable reference. */
 public function apply(array $document,string $phase):array {
  $lines=$document['lines']??[]; $refs=[]; $reference='crm-stock:'.$document['id'];
  if ($document['kind']==='receipt') {
   $levels=$this->resolve('Commerz\\Inventory\\Stock\\Contracts\\StockLevels');
   foreach($lines as $line){$request=['sellable_ref'=>'variant:'.$line['item_id'],'location_id'=>$line['to_location_id'],'quantity'=>(int)$line['quantity_units'],'reference'=>$reference.':'.$line['line_no']];$raw=$this->invoke($levels,'receive',$request);$refs[$line['line_no']]=(string)($raw['receipt_ref']??$request['reference']);}
   return ['refs'=>$refs];
  }
  $transfers=$this->resolve('Commerz\\Inventory\\Stock\\Contracts\\Transfers');
  foreach($lines as $line){$request=['sellable_ref'=>'variant:'.$line['item_id'],'from_location_id'=>$line['from_location_id'],'to_location_id'=>$line['to_location_id'],'quantity'=>(int)$line['quantity_units'],'reference'=>$reference.':'.$line['line_no']];
   if($phase==='dispatch'){ $created=$this->invoke($transfers,'create',$request); $transferId=(string)($created['id']??$created['transfer_id']??''); if($transferId==='')throw CommerceProblems::conflict('Commerz transfer did not return an id.'); $this->invoke($transfers,'dispatch',['transfer_id'=>$transferId,'reference'=>$request['reference']]); $refs[$line['line_no']]=$transferId; }
   elseif($phase==='receive'){ $transferId=$line['transfer_id']??null; if(!is_string($transferId)||$transferId==='')throw CommerceProblems::conflict('Transfer id is required for receipt.'); $this->invoke($transfers,'find',$transferId); $this->invoke($transfers,'receive',['transfer_id'=>$transferId,'reference'=>$request['reference']]); $refs[$line['line_no']]=$transferId; }
   else { $this->reverseLine($request,$refs,$line); }
  }
  return ['refs'=>$refs];
 }
 private function reverseLine(array $request,array &$refs,array $line):void { $movements=$this->resolve('Commerz\\Inventory\\Stock\\Contracts\\Movements'); $found=$this->invoke($movements,'list',['reference'=>$request['reference']]); $refs[$line['line_no']]=(string)($found[0]['id']??$request['reference']); $levels=$this->resolve('Commerz\\Inventory\\Stock\\Contracts\\StockLevels'); if(method_exists($levels,'adjust'))$request['quantity']=-$request['quantity']; $this->invoke($levels,'adjust',$request); }
 private function resolve(string $class):object { if(!function_exists('app')||!app()->bound($class))throw CommerceProblems::fromCode('commerce_unavailable',503);$driver=app($class);if(!is_object($driver))throw CommerceProblems::fromCode('commerce_unavailable',503);return $driver; }
 private function invoke(object $driver,string $method,mixed $payload):mixed { if(!method_exists($driver,$method))throw CommerceProblems::fromCode('commerce_unavailable',503);return $driver->{$method}($payload); }
}
