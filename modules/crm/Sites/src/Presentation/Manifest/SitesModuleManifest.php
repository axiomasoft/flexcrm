<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Sites\Presentation\Manifest;
use FlexCrm\Sdk\Access\PermissionScopes;
use FlexCrm\Modules\Sites\Application\Actions\{AcceptFormSubmissionAction,ActivateSiteReleaseAction,BindSiteDomainAction,BindStoreToReleaseAction,CreateSiteAction,PreviewSiteReleaseAction,PublishSiteAction,SavePageRevisionAction,SaveSiteFormRevisionAction};
use FlexCrm\Modules\Sites\Application\Queries\{ListSitePagesQuery,ListSitesQuery,PreviewPageRevisionQuery,ReadPublicFormReceiptQuery,ReadSiteReleaseOperationQuery,ResolvePublicSiteQuery};
use Flex\Sdk\Access\{PermissionCatalogContributor,PermissionDefinition};
use Flex\Sdk\Attributes\Operation;
use FlexCrm\Sdk\CellModuleManifest;
final readonly class SitesModuleManifest implements CellModuleManifest,PermissionCatalogContributor
{
 public function moduleSlug():string{return 'sites';} public function cellId():string{return 'crm';} public function composerPackage():string{return 'flexcrm/mod-sites';} public function ownedSchemas():array{return ['sites'];} public function serviceProviderClass():?string{return \FlexCrm\Modules\Sites\Infrastructure\SitesServiceProvider::class;} public function entityTypeContributors():array{return [];} public function permissionCatalogContributors():array{return [self::class];} public function settingsContributors():array{return [];} public function placements():array{return [];} public function rolePresetGrants():array{return [];} public function operationClasses():array{return [ListSitesQuery::class,CreateSiteAction::class,ListSitePagesQuery::class,SavePageRevisionAction::class,PreviewPageRevisionQuery::class,BindSiteDomainAction::class,PreviewSiteReleaseAction::class,PublishSiteAction::class,ReadSiteReleaseOperationQuery::class,ActivateSiteReleaseAction::class,ResolvePublicSiteQuery::class,SaveSiteFormRevisionAction::class,AcceptFormSubmissionAction::class,ReadPublicFormReceiptQuery::class];} public function eventConsumers():array{return [];} public function permissions():array{return array_map(static fn(array $p)=>new PermissionDefinition($p[0],'sites',$p[1],$p[1], supportedScopes: PermissionScopes::WORKSPACE),[['sites.site.read','View tenant sites'],['sites.site.manage','Edit tenant sites'],['sites.site.preview','Preview private site pages'],['sites.site.publish','Publish and roll back tenant site releases']]);}

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
