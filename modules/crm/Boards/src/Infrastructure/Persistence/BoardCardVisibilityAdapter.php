<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardCardVisibility;
use FlexCrm\Modules\Boards\Domain\Entities\Board;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class BoardCardVisibilityAdapter implements BoardCardVisibility
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface|null $db
     * @param (Closure(Board, string, list<string>, OperationContext): list<string>)|null $customFilter
     */
    public function __construct(
        private mixed $db = null,
        private ?Closure $customFilter = null,
    ) {}

    #[\NoDiscard]
    public function filterVisibleEntityIds(Board $board, string $entityType, array $entityIds, OperationContext $ctx): array
    {
        if (! in_array($board->companyId, $ctx->visibleCompanyIds, true)) {
            return [];
        }

        if ($board->isPersonalPlan() && $board->ownerUserId !== $ctx->actorUserId->value) {
            return [];
        }

        $normalized = [];
        foreach ($entityIds as $id) {
            $trimmed = strtolower(trim($id));
            if ($trimmed !== '') {
                $normalized[$trimmed] = $trimmed;
            }
        }
        if ($normalized === []) {
            return [];
        }
        $uniqueIds = array_values($normalized);

        if ($this->customFilter !== null) {
            /** @var list<string> $allowed */
            $allowed = ($this->customFilter)($board, $entityType, $uniqueIds, $ctx);
            $allowedSet = [];
            foreach ($allowed as $id) {
                $allowedSet[strtolower(trim($id))] = true;
            }

            return array_values(array_filter(
                $uniqueIds,
                static fn (string $id): bool => isset($allowedSet[$id]),
            ));
        }

        $conn = $this->connection();
        if ($conn === null) {
            return $uniqueIds;
        }

        if ($entityType === 'tasks.task' || $entityType === 'task') {
            $idsJson = json_encode($uniqueIds, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $rows = $conn->select(
                'SELECT t.id::text AS id
                 FROM tasks.tasks t
                 WHERE t.company_id = ?::uuid
                   AND t.deleted_at IS NULL
                   AND t.id IN (SELECT value::uuid FROM pg_catalog.jsonb_array_elements_text(?::jsonb))',
                [$board->companyId, $idsJson],
            );

            $visibleSet = [];
            foreach ($rows as $row) {
                $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);
                $id = strtolower(trim((string) ($data['id'] ?? '')));
                if ($id !== '') {
                    $visibleSet[$id] = true;
                }
            }

            return array_values(array_filter(
                $uniqueIds,
                static fn (string $id): bool => isset($visibleSet[$id]),
            ));
        }

        return $uniqueIds;
    }

    #[\NoDiscard]
    public function isEntityVisible(Board $board, string $entityType, string $entityId, OperationContext $ctx): bool
    {
        $normalized = strtolower(trim($entityId));
        if ($normalized === '') {
            return false;
        }

        $visible = $this->filterVisibleEntityIds($board, $entityType, [$normalized], $ctx);

        return in_array($normalized, $visible, true);
    }

    private function connection(): ?ConnectionInterface
    {
        if ($this->db instanceof Closure) {
            return ($this->db)();
        }

        return $this->db instanceof ConnectionInterface ? $this->db : null;
    }
}
