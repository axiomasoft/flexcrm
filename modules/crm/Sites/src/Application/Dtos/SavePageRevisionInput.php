<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Sites\Application\Dtos;
final readonly class SiteBlockInput { /** @param list<string> $props */ public function __construct(public string $type, public array $props = [], public ?string $id = null) {} }
final readonly class SavePageRevisionInput
{
    /** @param list<SiteBlockInput> $blocks */
    public function __construct(public string $siteId, public string $pageId, public int $expectedVersion, public int $schemaVersion, public string $title, public array $blocks = [], public ?string $copyFromRevision = null, public ?string $restoreFromRevision = null) {}
}
