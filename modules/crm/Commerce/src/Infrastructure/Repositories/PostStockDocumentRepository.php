<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Commerce\Infrastructure\Repositories;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
final readonly class PostStockDocumentRepository {
 public function __construct(private ScopedDatabasePort $database) {}
 private function db(){return $this->database->connection();}
 private function company():string{return $this->database->scope()->scopeId??throw CommerceProblems::denied();}
 public function list(array $store,array $filters=[]):array {
  $q=$this->db()->table('commerce.stock_documents as d')->where('d.company_id',$this->company())->where('d.store_id',$store['store_id']);
  foreach(['kind','state'] as $k)if(isset($filters[$k]))$q->where($k,$filters[$k]);
  return $q->orderByDesc('occurred_at')->orderByDesc('id')->limit(min(100,max(1,(int)($filters['limit']??25))))->get()->map(fn($r)=>(array)$r)->all();
 }
 public function find(string $id,bool $lock=false):array {
  $q=$this->db()->table('commerce.stock_documents')->where(['company_id'=>$this->company(),'id'=>$id]); if($lock)$q->lock('FOR UPDATE');
  $r=$q->first(); if($r===null)throw CommerceProblems::missing(); $row=(array)$r;
  $row['lines']=$this->db()->table('commerce.stock_document_lines')->where(['company_id'=>$this->company(),'document_id'=>$id])->orderBy('line_no')->get()->map(fn($x)=>(array)$x)->all(); return $row;
 }
 public function create(array $store,array $input):array { return $this->db()->transaction(fn()=> $this->createUnsafe($store,$input)); }
 private function createUnsafe(array $store,array $input):array {
  $kind=(string)($input['kind']??''); if(!in_array($kind,['receipt','transfer'],true))throw CommerceProblems::invalid();
  $source=(string)($input['warehouseId']??$input['source_location_id']??''); $target=$input['targetWarehouseId']??$input['target_location_id']??null;
  if($source===''||($kind==='transfer'&&(!is_string($target)||$target===''||$target===$source)))throw CommerceProblems::invalid(); $lines=$input['lines']??[]; if(!is_array($lines)||$lines===[])throw CommerceProblems::invalid();
  $id=UuidV7::generate(); $company=$this->company(); $number=(string)($input['number']??('SD-'.strtoupper(substr(str_replace('-','',$id),0,16))));
  $this->db()->table('commerce.stock_documents')->insert(['company_id'=>$company,'id'=>$id,'store_id'=>$store['store_id'],'source_location_id'=>$source,'target_location_id'=>$target,'number'=>$number,'kind'=>$kind,'occurred_at'=>$input['documentAt']??$input['occurred_at']??now(),'source_ref'=>$input['basisRef']??$input['source_ref']??null,'operation_id'=>UuidV7::generate()]);
  foreach(array_values($lines) as $i=>$line){$rawQty=$line['quantity_units']??$line['quantity']??null;if(!(is_int($rawQty)||(is_string($rawQty)&&preg_match('/\A[0-9]+\z/',$rawQty)===1)))throw CommerceProblems::invalid();$qty=(int)$rawQty;if($qty<=0)throw CommerceProblems::invalid();$this->db()->table('commerce.stock_document_lines')->insert(['company_id'=>$company,'document_id'=>$id,'line_no'=>$i+1,'item_id'=>$line['variantId']??$line['item_id']??throw CommerceProblems::invalid(),'from_location_id'=>$kind==='receipt'?null:$source,'to_location_id'=>$kind==='receipt'?$source:$target,'unit'=>$line['unit']??'unit','quantity_units'=>$qty,'operation_id'=>UuidV7::generate()]);} return $this->find($id);
 }
 public function update(string $id,array $input):array {$d=$this->find($id,true);if($d['state']!=='draft')throw CommerceProblems::conflict('Posted stock document lines are immutable.');if((int)($input['expectedVersion']??0)!==(int)$d['version'])throw CommerceProblems::fromCode('version_conflict',409);$data=['version'=>(int)$d['version']+1,'updated_at'=>now()];if(isset($input['basisRef']))$data['source_ref']=$input['basisRef'];if(isset($input['documentAt']))$data['occurred_at']=$input['documentAt'];$this->db()->table('commerce.stock_documents')->where(['company_id'=>$this->company(),'id'=>$id])->update($data);return $this->find($id);}
 public function cancel(string $id,int $expected):array {$d=$this->find($id,true);if((int)$d['version']!==$expected||$d['state']!=='draft')throw CommerceProblems::conflict();$this->db()->table('commerce.stock_documents')->where(['company_id'=>$this->company(),'id'=>$id])->update(['state'=>'cancelled','version'=>$expected+1,'updated_at'=>now()]);return $this->find($id);}
 public function markPending(string $id,string $field,?string $operationId=null):void {$expectedState=$field==='receive'?'in_transit':'draft';$data=['updated_at'=>now()];if($field==='dispatch')$data['state']='posting';if($operationId!==null){$data[$field.'_operation_id']=$operationId;$data[$field.'_state']='pending';}$this->db()->table('commerce.stock_documents')->where(['company_id'=>$this->company(),'id'=>$id])->where('state',$expectedState)->update($data);}
 public function markIntent(string $id,string $field,string $operation,string $state='pending'):array {$d=$this->find($id,true);$this->db()->table('commerce.stock_documents')->where(['company_id'=>$this->company(),'id'=>$id])->update([$field.'_operation_id'=>$operation,$field.'_state'=>$state,'state'=>$field==='dispatch'?'posting':'in_transit','version'=>(int)$d['version']+1,'updated_at'=>now()]);return $this->find($id);}
 public function settle(string $id,string $field,string $state,array $refs=[]):void {$d=$this->find($id,true);$data=[$field.'_state'=>$state,'updated_at'=>now(),'version'=>(int)$d['version']+1];if($state==='confirmed'){if($field==='dispatch'){$data['dispatched_at']=now();if($d['kind']==='transfer'){$data['state']='in_transit';}else{$data['state']='posted';$data['posted_at']=now();}}else{$data['received_at']=now();$data['state']='posted';$data['posted_at']=now();}}$this->db()->table('commerce.stock_documents')->where(['company_id'=>$this->company(),'id'=>$id])->update($data);foreach($refs as $line=>$ref){$values=['receipt_ref'=>$ref,'state'=>$state==='confirmed'?'applied':$state,'updated_at'=>now()];if($field==='dispatch'&&$d['kind']==='transfer')$values['transfer_id']=$ref;$this->db()->table('commerce.stock_document_lines')->where(['company_id'=>$this->company(),'document_id'=>$id,'line_no'=>(int)$line])->update($values);}}
}
