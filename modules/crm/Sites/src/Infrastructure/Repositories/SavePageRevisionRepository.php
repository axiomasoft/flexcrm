<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Sites\Infrastructure\Repositories;
use Closure;
use FlexCrm\Modules\Sites\Application\Dtos\SavePageRevisionInput;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
final readonly class SavePageRevisionRepository
{
    public function __construct(private Closure|ConnectionInterface $db) {}
    public function save(string $companyId, string $actorId, SavePageRevisionInput $input, ?string $operationId = null): array
    {
        $db = $this->db instanceof Closure ? ($this->db)() : $this->db;
        return $db->transaction(function () use ($db, $companyId, $actorId, $input, $operationId): array {
            $page = $db->selectOne('SELECT * FROM sites.pages WHERE company_id = ?::uuid AND site_id = ?::uuid AND id = ?::uuid FOR UPDATE', [$companyId, $input->siteId, $input->pageId]);
            if ($page === null) throw new DomainProblem(ProblemCategory::NotFound, 'sites.page_not_found', 'Site page not found.');
            if ((int) $page->version !== $input->expectedVersion) throw new DomainProblem(ProblemCategory::Conflict, 'sites.version_conflict', 'Page version conflict.', context: ['currentVersion' => (int) $page->version]);
            $blocks = $this->sanitizeBlocks($input->blocks);
            $digest = hash('sha256', json_encode(['schemaVersion'=>$input->schemaVersion,'title'=>trim($input->title),'blocks'=>$blocks], JSON_THROW_ON_ERROR), true);
            $revisionNo = ((int) ($db->scalar('SELECT COALESCE(max(revision_no), 0) FROM sites.page_versions WHERE company_id = ?::uuid AND site_id = ?::uuid AND page_id = ?::uuid', [$companyId,$input->siteId,$input->pageId]) ?? 0)) + 1;
            $revisionId = (string) Str::uuid();
            $db->insert('INSERT INTO sites.page_versions (company_id,id,site_id,page_id,revision_no,title,blocks,digest,schema_version) VALUES (?::uuid,?::uuid,?::uuid,?::uuid,?,?,?::jsonb,?,?)', [$companyId,$revisionId,$input->siteId,$input->pageId,$revisionNo,trim($input->title),json_encode($blocks,JSON_THROW_ON_ERROR),$digest,$input->schemaVersion]);
            $updated = $db->update('UPDATE sites.pages SET draft_no = ?, version = version + 1, editor_id = ?::uuid, updated_at = pg_catalog.clock_timestamp() WHERE company_id = ?::uuid AND site_id = ?::uuid AND id = ?::uuid AND version = ?', [$revisionNo,$actorId,$companyId,$input->siteId,$input->pageId,$input->expectedVersion]);
            if ($updated !== 1) throw new DomainProblem(ProblemCategory::Conflict, 'sites.version_conflict', 'Page version conflict.');
            return ['id'=>$revisionId,'siteId'=>$input->siteId,'pageId'=>$input->pageId,'revisionNo'=>$revisionNo,'title'=>trim($input->title),'schemaVersion'=>$input->schemaVersion,'blocks'=>$blocks,'version'=>$input->expectedVersion+1,'digest'=>bin2hex($digest),'operationId'=>$operationId];
        });
    }
    private function sanitizeBlocks(array $blocks): array
    {
        if (count($blocks) > 200) throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Too many blocks.');
        $allowed = ['hero','text','image','button','columns','spacer','form'];
        return array_map(function (mixed $block) use ($allowed): array {
            if (!is_array($block) || !is_string($block['type'] ?? null) || !in_array($block['type'], $allowed, true)) throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Unsupported block.');
            $props = $block['props'] ?? [];
            if (!is_array($props)) throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Block properties must be an object.');
            $json = json_encode($props, JSON_THROW_ON_ERROR);
            if (preg_match('/<script|on[a-z]+\\s*=|javascript:/i', $json) === 1) throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Unsafe block properties.');
            return ['id'=>(string)($block['id'] ?? Str::uuid()),'type'=>$block['type'],'props'=>$props];
        }, array_values($blocks));
    }
}
