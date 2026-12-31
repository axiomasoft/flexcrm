<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets;

use FlexCrm\Modules\Spreadsheets\Application\Actions\ApplySheetProposalAction;
use FlexCrm\Modules\Spreadsheets\Application\Actions\CreateUniverSheetAction;
use FlexCrm\Modules\Spreadsheets\Application\Actions\ExportRangeCsvAction;
use FlexCrm\Modules\Spreadsheets\Application\Queries\DescribeWorkbookQuery;
use FlexCrm\Modules\Spreadsheets\Application\Queries\ReadSheetRangeQuery;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Providers\SpreadsheetsServiceProvider;
use FlexCrm\Sdk\CellModuleManifest;

/**
 * Declarative `Spreadsheets` module manifest for the `files` cell (4 MCP tools + Wire/REST operations).
 */
final readonly class SpreadsheetsModuleManifest implements CellModuleManifest
{
    public function moduleSlug(): string
    {
        return 'spreadsheets';
    }

    public function cellId(): string
    {
        return 'files';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-spreadsheets';
    }

    public function ownedSchemas(): array
    {
        return ['sheets'];
    }

    public function operationClasses(): array
    {
        return [
            DescribeWorkbookQuery::class,
            ReadSheetRangeQuery::class,
            ExportRangeCsvAction::class,
            ApplySheetProposalAction::class,
            CreateUniverSheetAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return SpreadsheetsServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
