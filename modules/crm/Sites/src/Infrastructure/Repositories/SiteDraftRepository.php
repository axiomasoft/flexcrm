<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Sites\Infrastructure\Repositories;
use Illuminate\Database\ConnectionInterface;
final readonly class SiteDraftRepository
{ public function __construct(private ConnectionInterface $db) {} public function find(string $companyId,string $siteId,string $pageId): ?array { $row=$this->db->selectOne('SELECT * FROM sites.page_versions WHERE company_id=?::uuid AND site_id=?::uuid AND page_id=?::uuid ORDER BY revision_no DESC LIMIT 1',[$companyId,$siteId,$pageId]); return $row===null?null:(array)$row; } }
