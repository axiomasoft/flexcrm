<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Persistence;

use RuntimeException;

final class PgHierarchySupport
{
    public static function currentOrgEpoch(PgConnectionResolver $connections): int
    {
        $row = $connections->connection()->selectOne(
            'SELECT org_epoch FROM org.org_tree_meta WHERE id = 1',
            [],
            false,
        );
        $epoch = is_array($row) ? ($row['org_epoch'] ?? null) : ($row->org_epoch ?? null);
        if ($epoch === null) {
            throw new RuntimeException('Missing org.org_tree_meta singleton row.');
        }

        return (int) $epoch;
    }

    /**
     * @param  array<string, string>  $pathRewrites
     */
    public static function encodePathRewrites(array $pathRewrites): string
    {
        $entries = [];
        foreach ($pathRewrites as $id => $newPath) {
            $entries[] = ['id' => $id, 'new_path' => $newPath];
        }

        return json_encode($entries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
