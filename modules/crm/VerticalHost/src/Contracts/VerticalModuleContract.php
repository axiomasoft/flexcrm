<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Contracts;

use Packman\Modules\Data\Lifecycle\ModuleManifest;

interface VerticalModuleContract
{
    public function moduleManifest(): ModuleManifest;

    public function schemaSetName(): string;

    public function tariffSlot(): string;

    /** @return list<array<string, mixed>> */
    public function roleTemplates(): array;

    /** @return list<array<string, mixed>> */
    public function processTemplateDrafts(): array;

    /** @return list<array<string, mixed>> */
    public function driveProfiles(): array;

    /** @return list<string> */
    public function discussionEntityTypes(): array;

    /** @return list<array<string, mixed>> */
    public function mcpToolDefinitions(): array;

    public function tombstoneResolver(): VerticalTombstoneResolverPort;
}
