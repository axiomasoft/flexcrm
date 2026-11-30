<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Panels\Repositories;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Packman\Panels\Exceptions\SavedViews\SavedViewException;
use Packman\Panels\SavedViews\Data\SavedViewRef;
use Packman\Panels\SavedViews\Data\ViewScope;
use stdClass;

final class PgSavedViewRepository
{
    private const string VIEWS = 'tasks.sys_saved_views';
    private const string SCOPES = 'tasks.sys_saved_view_scopes';

    public function find(Connection $db, string $id): ?stdClass
    {
        return $db->table(self::VIEWS)->where('id', $id)->first();
    }

    /** @return list<SavedViewRef> */
    public function list(Connection $db, ViewScope $scope): array
    {
        return $this->viewsIn($db, $scope)->get()->map(self::reference(...))->all();
    }

    /** @param array<string, mixed> $values */
    public function save(Connection $db, ViewScope $scope, ?string $id, string $expectedRevision, array $values): SavedViewRef
    {
        $scopeKey = self::scopeKey($scope);
        $this->lockScope($db, $scope);
        $views = $this->viewsIn($db, $scope);
        if ($id === null) {
            $id = (string) \Illuminate\Support\Str::uuid7();
            $default = !$views->exists();
            $row = $values + [
                'id' => $id, 'entity_code' => $scope->entityHandle, 'scope_key' => $scopeKey,
                'workspace_id' => $scope->workspaceId, 'owner_kind' => $scope->ownerKind, 'owner_id' => $scope->ownerId,
                'revision' => 1, 'is_default' => $default, 'default_scope_key' => $default ? $scopeKey : null,
                'position' => 0,
            ];
            $db->table(self::VIEWS)->insert($row);

            return self::reference((object) $row);
        }
        $row = $views->where('id', $id)->lockForUpdate()->first();
        if ($row === null || (string) $row->revision !== $expectedRevision) {
            throw SavedViewException::conflict();
        }
        unset($values['created_at'], $values['created_by']);
        $values['revision'] = (int) $row->revision + 1;
        if ($views->update($values) !== 1) {
            throw SavedViewException::conflict();
        }

        return self::reference((object) ($values + (array) $row));
    }

    public function delete(Connection $db, ViewScope $scope, string $id): void
    {
        $this->lockScope($db, $scope);
        $target = $this->viewsIn($db, $scope)->where('id', $id);
        $row = $target->lockForUpdate()->first();
        if ($row === null || $target->delete() !== 1) {
            throw SavedViewException::conflict();
        }
        if ($row->is_default) {
            $remaining = $this->viewsIn($db, $scope);
            $replacement = (clone $remaining)->first();
            if ($replacement !== null) {
                $this->markDefault($remaining->where('id', $replacement->id), self::scopeKey($scope));
            }
        }
    }

    public function setDefault(Connection $db, ViewScope $scope, string $id): SavedViewRef
    {
        $this->lockScope($db, $scope);
        $views = $this->viewsIn($db, $scope);
        $target = (clone $views)->where('id', $id);
        $row = $target->lockForUpdate()->first() ?? throw SavedViewException::conflict();
        if (!$row->is_default) {
            $views->where('is_default', true)->update(['is_default' => false, 'default_scope_key' => null]);
            $this->markDefault($target, self::scopeKey($scope));
            $row->is_default = true;
        }

        return self::reference($row);
    }

    public function allowSharedMutation(Connection $db): void
    {
        $db->selectOne("SELECT pg_catalog.set_config('flexcrm.manage_shared_views', 'on', true)", [], false);
    }

    public static function scope(stdClass $row): ViewScope
    {
        return new ViewScope($row->entity_code, $row->workspace_id, $row->owner_kind, $row->owner_id);
    }

    private static function reference(stdClass $row): SavedViewRef
    {
        return new SavedViewRef($row->id, self::scope($row), $row->kind, (string) $row->revision, (bool) $row->is_default);
    }

    private function viewsIn(Connection $db, ViewScope $scope): Builder
    {
        return $db->table(self::VIEWS)->where('entity_code', $scope->entityHandle)
            ->where('scope_key', self::scopeKey($scope))->orderBy('position')->orderBy('id');
    }

    private function lockScope(Connection $db, ViewScope $scope): void
    {
        $values = ['entity_code' => $scope->entityHandle, 'scope_key' => self::scopeKey($scope)];
        $db->table(self::SCOPES)->insertOrIgnore($values);
        if ($db->table(self::SCOPES)->where($values)->lockForUpdate()->first() === null) {
            throw SavedViewException::denied();
        }
    }

    private function markDefault(Builder $target, string $scopeKey): void
    {
        if ($target->update(['is_default' => true, 'default_scope_key' => $scopeKey]) !== 1) {
            throw SavedViewException::conflict();
        }
    }

    private static function scopeKey(ViewScope $scope): string
    {
        $composite = implode('', array_map(
            static fn (?string $value): string => $value === null ? 'N;' : strlen($value).':'.$value.';',
            [$scope->entityHandle, $scope->workspaceId, $scope->ownerKind, $scope->ownerId],
        ));

        return $scope->workspaceId.':'.$scope->ownerId.':'.$composite;
    }
}
