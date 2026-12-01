<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Unit;

use FlexCrm\Verticals\Construction\Domain\ConstructionVerticalModule;
use FlexCrm\Verticals\Construction\Domain\SubcontractorDtoStripper;
use FlexCrm\Verticals\Construction\Infrastructure\VaulterObjectDriveAdapter;
use PHPUnit\Framework\TestCase;

final class L2IntercompanyDualProjectionAndZeroPollutionTest extends TestCase
{
    public function testMirrorPayloadOnlyKeepsSubcontractScopeAndRate(): void
    {
        $projection = SubcontractorDtoStripper::mirrorWorkOrder([
            'id' => 'id', 'title' => 'Installation', 'subcontract_amount_minor' => 135_000,
            'contract_amount_excl_vat_minor' => 999_999, 'gc_margin' => 25000,
            'estimate' => ['current_rates' => [15_000, 12_000]],
        ]);
        self::assertSame(['id' => 'id', 'title' => 'Installation', 'subcontract_amount_minor' => 135_000], $projection);
        self::assertSame(['id' => 'id'], SubcontractorDtoStripper::mirrorWorkOrder(['id' => 'id', 'title' => ['hidden' => 1]]));
    }

    public function testManifestKeepsApprovalDraftsAndOfficeProfilesScoped(): void
    {
        $vertical = new ConstructionVerticalModule();
        $manifest = ConstructionVerticalModule::metadata();
        self::assertSame('vert-construction', $vertical->schemaSetName());
        self::assertSame('app:construction', $vertical->tariffSlot());
        self::assertCount(6, $vertical->roleTemplates());
        self::assertSame('draft', $vertical->processTemplateDrafts()[0]['status']);
        self::assertTrue($manifest['zero_runtime_ddl']);
        self::assertFalse($vertical->driveProfiles()[0]['inherit_grants_default']);
        self::assertSame('/04_Фотофиксация/WO-019aec7a-15e1-7c55-9203-dfc0e3ae0881',
            VaulterObjectDriveAdapter::photoPath('019aec7a-15e1-7c55-9203-dfc0e3ae0881'));
    }
}
