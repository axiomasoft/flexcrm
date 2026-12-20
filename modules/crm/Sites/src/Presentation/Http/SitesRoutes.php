<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Sites\Presentation\Http;
use FlexCrm\Modules\Sites\Application\Actions\{CreateSiteAction,CreateSiteInput,SavePageRevisionAction};
use FlexCrm\Modules\Sites\Application\Dtos\SavePageRevisionInput;
use FlexCrm\Modules\Sites\Application\Queries\{ListSitePagesInput,ListSitePagesQuery,ListSitesInput,ListSitesQuery,PreviewPageRevisionInput,PreviewPageRevisionQuery};
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
final class SitesRoutes
{
 public static function register(): void
 {
  Route::prefix('api/v1/sites')->middleware(['api'])->group(static function (): void {
   Route::get('/', static fn(Request $r,ListSitesQuery $q,OperationContext $ctx) => response()->json($q->execute(new ListSitesInput($r->query('q'),(int)$r->integer('limit',50)),$ctx)));
   Route::post('/', static fn(Request $r,CreateSiteAction $a,OperationContext $ctx) => response()->json($a->execute(new CreateSiteInput((string)$r->input('hostname')),$ctx),201));
   Route::get('/{site}/pages', static fn(string $site,Request $r,ListSitePagesQuery $q,OperationContext $ctx) => response()->json($q->execute(new ListSitePagesInput($site,$r->query('q'),(int)$r->integer('limit',50)),$ctx)))->whereUuid('site');
   Route::post('/{site}/pages', static fn(string $site,Request $r,SavePageRevisionAction $a,OperationContext $ctx) => response()->json($a->execute(new SavePageRevisionInput($site,(string)$r->input('pageId'),1,(int)$r->input('schemaVersion',1),(string)$r->input('title'),(array)$r->input('blocks',[])),$ctx),201))->whereUuid('site');
   Route::post('/{site}/pages/{page}/revisions', static fn(string $site,string $page,Request $r,SavePageRevisionAction $a,OperationContext $ctx) => response()->json($a->execute(new SavePageRevisionInput($site,$page,(int)$r->input('expectedVersion'),(int)$r->input('schemaVersion',1),(string)$r->input('title',''),(array)$r->input('blocks',[]),$r->input('copyFromRevision'),$r->input('restoreFromRevision')),$ctx),201))->whereUuid(['site','page']);
   Route::get('/{site}/pages/{page}/preview', static fn(string $site,string $page,Request $r,PreviewPageRevisionQuery $q,OperationContext $ctx) => response()->json($q->execute(new PreviewPageRevisionInput($site,$page,(string)$r->query('width','wide')),$ctx)))->whereUuid(['site','page']);
  });
 }
}
