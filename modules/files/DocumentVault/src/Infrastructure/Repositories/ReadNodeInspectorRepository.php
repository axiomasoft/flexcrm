<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Repositories;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ReadNodeInspectorInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\ProjectDriveProfile;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\WorkspacePageCursor;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Access\ValueObjects\AccessSource;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Data\Snapshots\ActivityEntrySnapshot;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Profiles\ProfilePolicy;
use Vaulter\Drive\Vaulter;

final readonly class ReadNodeInspectorRepository
{
    public function __construct(
        private ReadDrivePageRepository $pages,
        private WorkspacePageCursor $cursors,
        private Vaulter $vaulter,
        private AccessResolver $access,
        private ProfilePolicy $profiles,
        private ReadProjectWriteScopeClient $projects,
    ) {}

    public function read(FilesDrivePrincipal $actor, ReadNodeInspectorInput $input, Request $request): array
    {
        $drive = $this->pages->driveOf($actor, $input->node);

        return $this->projects->read($actor->scope, $drive, function (Connection $db) use ($actor, $drive, $input, $request): array {
            $actor->assertCurrent($db);
            [$node] = $this->visible($db, $actor, $drive, [$input->node], $request);
            $storage = $this->storage($db, $actor, $drive);
            $handle = $this->vaulter->drive($storage)->actingAs($actor);
            $profile = $handle->profile();
            $abilities = $node['abilities'];
            $hints = $actor->inspectorHints() ?: $input->sections;
            $projectWrite = $storage->owner_type !== ProjectDriveProfile::OWNER
                || $this->projects->admitsInspectorPreview($actor, AccessScope::forDrive($storage));
            $allowed = [
                'properties' => true,
                'access' => true,
                'activity' => $abilities['view'],
                'preview' => $node['kind'] !== 'folder' && $abilities['view']
                    && ($node['kind'] !== 'file' || $abilities['download'])
                    && in_array($node['scan_status'], ['clean', 'not_required'], true),
                'grants' => $abilities['manage'] && $this->profiles->featureEnabled($profile, 'grants'),
                'shares' => $abilities['share'] && $profile->getKey() !== 'personal'
                    && $this->profiles->featureEnabled($profile, 'share_links'),
                'revisions' => $node['kind'] === 'file' && $abilities['view'],
                'move' => $projectWrite && ($abilities['move'] ?? false),
                'copy' => $projectWrite && ($abilities['copy'] ?? false),
                'trash' => $projectWrite && ($abilities['trash'] ?? false),
                'revision_add' => $projectWrite && $node['kind'] === 'file' && ($abilities['edit'] ?? false),
                'revision_restore' => $projectWrite && $node['kind'] === 'file' && ($abilities['edit'] ?? false),
                'grant_add' => $projectWrite && $abilities['manage'] && $this->profiles->featureEnabled($profile, 'grants'),
                'grant_revoke' => $projectWrite && $abilities['manage'] && $this->profiles->featureEnabled($profile, 'grants'),
                'share_add' => $projectWrite && $abilities['share'] && $profile->getKey() !== 'personal' && $this->profiles->featureEnabled($profile, 'share_links'),
                'share_revoke' => $projectWrite && $abilities['share'] && $profile->getKey() !== 'personal' && $this->profiles->featureEnabled($profile, 'share_links'),
            ];
            foreach ($allowed as $capability => $enabled) {
                $allowed[$capability] = $enabled && in_array($capability, $hints, true);
            }
            $sections = [];
            foreach ($input->sections as $section) {
                if (!$allowed[$section]) {
                    throw new AccessDeniedHttpException();
                }
                // Grants, links and binary content use their own authorized Vaulter requests.
                $sections[$section] = match ($section) {
                    'access' => $this->reasons($db, $actor, $drive, $input->node),
                    'activity' => $this->activity($db, $actor, $handle, $drive, $input),
                    'properties' => ['inherits' => $node['inherits_access'], 'createdAt' => $node['created_at']],
                    default => ['available' => true],
                };
            }
            [$current] = $this->visible($db, $actor, $drive, [$input->node], $request);
            if ($current['etag'] !== $node['etag']) {
                throw new AccessDeniedHttpException();
            }

            $actor->assertCurrent($db);

            return ['node' => $node, 'capabilities' => array_keys(array_filter($allowed)), 'sections' => $sections];
        }, previewCreate: $actor->hasInspectorWriteHints() || $actor->mayProjectCreate());
    }

    /** Resolves the whole selection through the F3.1 root, project and node predicates. */
    public function visible(Connection $db, FilesDrivePrincipal $actor, string $drive, array $ids, Request $request): array
    {
        $query = $this->pages->candidates($db, $actor, $drive)->whereIn('n.id', $ids);
        $this->pages->published($query);
        if ($query->count('n.id') !== count($ids)) {
            throw new NotFoundHttpException();
        }
        $items = $this->pages->resources($db, $actor, $ids, $request);
        if (array_column($items, 'id') !== $ids || array_unique(array_column($items, 'drive_id')) !== [$drive]) {
            throw new NotFoundHttpException();
        }

        return $items;
    }

    public function handle(Connection $db, FilesDrivePrincipal $actor, string $drive): DriveHandle
    {
        return $this->vaulter->drive($this->storage($db, $actor, $drive))->actingAs($actor);
    }

    private function storage(Connection $db, FilesDrivePrincipal $actor, string $drive): Drive
    {
        return Drive::on($db->getName())->useWritePdo()->where('tenant_id', $actor->scope->scopeId)
            ->where('status', 'active')->whereKey($drive)->first() ?? throw new NotFoundHttpException();
    }

    /** Explain only the current reader's own access, without exposing other subjects or hidden ancestors. */
    private function reasons(Connection $db, FilesDrivePrincipal $actor, string $drive, string $id): array
    {
        $node = Node::on($db->getName())->useWritePdo()->where('tenant_id', $actor->scope->scopeId)
            ->where('drive_id', $drive)->whereNull('trashed_at')->whereKey($id)->first() ?? throw new NotFoundHttpException();
        $decision = $this->access->explain($actor, Ability::View, $node);
        if (!$decision->allowed) {
            throw new NotFoundHttpException();
        }

        return array_map(static fn (AccessSource $source): array => [
            'kind' => $source->grantId === null ? 'policy' : ($source->inherited ? 'inherited' : 'direct'),
            'role' => $source->role, 'expiresAt' => $source->expiresAt?->format(DATE_ATOM),
        ], $decision->sources);
    }

    private function activity(Connection $db, FilesDrivePrincipal $actor, DriveHandle $handle, string $drive, ReadNodeInspectorInput $input): array
    {
        $context = $this->cursors->nodesContext($db, $actor, ['operation' => 'files.nodes.inspector', 'node' => $input->node,
            'sections' => $input->sections], $drive);
        $page = $handle->activity()->forNode($input->node, new ListOptions(25, $this->cursors->open($input->cursor, $context)));

        return [
            'items' => array_map(static fn (ActivityEntrySnapshot $entry): array => [
                'id' => $entry->id, 'verb' => $entry->verb, 'createdAt' => $entry->createdAt->format(DATE_ATOM),
            ], $page->items),
            'nextCursor' => $this->cursors->seal($page->nextCursor, $context),
        ];
    }
}
