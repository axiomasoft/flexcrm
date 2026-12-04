<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\ValueObjects;

/**
 * External contractor & supervision role kinds on a construction site (`app:construction_external`).
 */
enum ContractorRoleKind: string
{
    case Subcontractor = 'subcontractor';
    case TechnicalSupervision = 'technical_supervision';
    case DesignerSupervision = 'designer_supervision';

    #[\NoDiscard]
    public function defaultPresetKey(): string
    {
        return match ($this) {
            self::Subcontractor => 'construction.subcontractor_foreman',
            self::TechnicalSupervision, self::DesignerSupervision => 'construction.subcontractor_viewer',
        };
    }
}
