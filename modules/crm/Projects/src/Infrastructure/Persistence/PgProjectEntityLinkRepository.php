<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectEntityLinkRepository;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectEntityLink;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class PgProjectEntityLinkRepository implements ProjectEntityLinkRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    #[\NoDiscard]
    public function listByProject(string $projectId): array
    {
        $rows = $this->connection()->select(
            'SELECT * FROM projects.project_entity_links
             WHERE project_id = ?::uuid
             ORDER BY linked_at ASC, entity_type ASC, entity_id ASC',
            [$projectId],
        );

        $links = [];
        foreach ($rows as $row) {
            $links[] = $this->hydrate($row);
        }

        return $links;
    }

    public function upsertLink(ProjectEntityLink $link): ProjectEntityLink
    {
        $row = $this->connection()->selectOne(
            'INSERT INTO projects.project_entity_links (
                id, project_id, company_id, entity_type, entity_id, expose_summary_to_guests
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?
            ) ON CONFLICT (project_id, entity_type, entity_id) DO UPDATE
                SET expose_summary_to_guests = EXCLUDED.expose_summary_to_guests
            RETURNING *',
            [
                $link->id,
                $link->projectId,
                $link->companyId,
                $link->entityType,
                $link->entityId,
                $link->exposeSummaryToGuests,
            ],
            false,
        );

        return $row !== null ? $this->hydrate($row) : $link;
    }

    public function removeLink(string $projectId, string $entityType, string $entityId): bool
    {
        return $this->connection()->affectingStatement(
            'DELETE FROM projects.project_entity_links
             WHERE project_id = ?::uuid
               AND entity_type = ?
               AND entity_id = ?::uuid',
            [$projectId, $entityType, $entityId],
        ) > 0;
    }

    private function hydrate(object|array $row): ProjectEntityLink
    {
        $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);

        return new ProjectEntityLink(
            id: (string) ($data['id'] ?? ''),
            projectId: (string) ($data['project_id'] ?? ''),
            companyId: (string) ($data['company_id'] ?? ''),
            entityType: (string) ($data['entity_type'] ?? ''),
            entityId: (string) ($data['entity_id'] ?? ''),
            exposeSummaryToGuests: (bool) ($data['expose_summary_to_guests'] ?? false),
            linkedAt: (string) ($data['linked_at'] ?? ''),
        );
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
