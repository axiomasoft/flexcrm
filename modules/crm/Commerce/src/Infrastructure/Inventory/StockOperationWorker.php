<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Commerce\Infrastructure\Inventory;
use App\Operations\CrmOperationIntentHandler;
use FlexChassis\Kernel\Json\{JcsCanonicalizer,JcsDigest};
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\PostStockDocumentRepository;
readonly class StockOperationWorker implements CrmOperationIntentHandler {
 public function __construct(private PostStockDocumentRepository $repo, private JcsCanonicalizer $canonical, private CommerzStockDocuments $commerz) {}
 public function kind():string{return 'commerce.stock';}
 public function maxReconciliationAttempts():int{return 8;}
 public function authorize(ScopeContext $scope,string $actorId,string $subjectId,string $action):void {if($scope->scopeId===null||$scope->actorId!==$actorId||$subjectId==='')throw CommerceProblems::denied();$this->repo->find($subjectId);}
 public function reconcile(array $command,int $deadlineNs):?array {$p=$command['payload'];if(($p['document_id']??null)===null){return null;}$d=$this->repo->find($p['document_id']);$field=$p['phase']==='receive'?'receive_state':'dispatch_state';if(($d[$field]??null)!=='confirmed')return null;$digest=$this->canonical->canonicalizeValue([$command['operation_id'],$command['input_digest'],$p['phase'],'reconciled'],zeroFloat:true);return ['state'=>'succeeded','result_ref'=>$d['id'],'receipt_digest'=>JcsDigest::ofCanonical($digest)->value];}
 public function submit(array $command,int $deadlineNs):array {
  $payload=$command['payload'];$doc=$this->repo->find($payload['document_id']);
  try{$result=$this->commerz->apply($doc,$payload['phase']);}catch(\Throwable){return ['state'=>'uncertain','error_code'=>'operation.unconfirmed'];}
  if(hrtime(true)>=$deadlineNs)return ['state'=>'uncertain','error_code'=>'operation.unconfirmed'];
  $digest=$this->canonical->canonicalizeValue([$command['operation_id'],$command['input_digest'],$payload['phase'],$result],zeroFloat:true);
  $refs=$result['refs']??[];
  return ['state'=>'succeeded','result_ref'=>$doc['id'],'references'=>$refs,'receipt_digest'=>JcsDigest::ofCanonical($digest)->value];
 }
 public function project(array $command,array $outcome):void {if(($outcome['state']??'')!=='succeeded')return;$p=$command['payload'];$refs=$outcome['references']??[];$this->repo->settle($p['document_id'],$p['phase']==='receive'?'receive':'dispatch','confirmed',$refs);}
}
