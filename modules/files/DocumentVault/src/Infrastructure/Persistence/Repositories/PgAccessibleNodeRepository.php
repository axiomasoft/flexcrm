<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Domain\Acl\AccessibleNodeRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries\AccessibleNodes;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Models\Node;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Drive\Enums\Access\Effect;
use Vaulter\Drive\Access\PermissionDriverManager;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Models\Drive;

final readonly class PgAccessibleNodeRepository implements AccessibleNodeRepository
{
    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private PermissionDriverManager $drivers,
        private AccessibleNodes $nodes,
        private AccessResolver $access,
    ) {}

    /** The caller already holds a verified Files transaction. Root access gates the whole drive. */
    public function candidates(Connection $db, FilesDrivePrincipal $actor, string $drive): Builder
    {
        $actor->assertCurrent($db);
        $scope = $actor->scope;
        $storage = Drive::on($db->getName())->useWritePdo()->where('tenant_id', $scope->scopeId)
            ->where('status', 'active')->whereKey($drive)->first();
        if ($storage === null || (!in_array($storage->profile, ['company', 'department', 'personal'], true)
                && !($storage->profile === 'crm-entity' && $storage->owner_type === 'projects.project'))
            || $storage->root_node_id === null) {
            throw new NotFoundHttpException();
        }
        $access = AccessScope::forDrive($storage);
        $driver = $this->drivers->forProfile($storage->profile);
        if ($driver->override($actor, $access) === Effect::Deny) {
            throw new NotFoundHttpException();
        }
        $root = Node::on($db->getName())->useWritePdo()->where('tenant_id', $scope->scopeId)
            ->where('drive_id', $drive)->whereNull('parent_id')->whereNull('trashed_at')
            ->where('kind', 'folder')->whereKey($storage->root_node_id)->first();
        if ($root === null || !$this->access->can($actor, Ability::View, $root)) {
            throw new NotFoundHttpException();
        }
        $subjects = $this->drivers->subjectsFor($driver, $actor, $access);
        $driveWide = false;
        foreach ($subjects as $subject) {
            $decision = $driver->resolve($subject, $actor, $access);
            if ($decision !== null && !$decision->isExpired() && Ability::View->satisfiedBy($decision->effectiveBits())) {
                $driveWide = true;
                break;
            }
        }

        return $this->nodes->candidates($db, $scope->scopeId, $drive, $subjects, $driveWide);
    }

    public function listIds(ScopeContext $scope, Authorizable $actor, string $drive, ?string $after, int $limit): array
    {
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || !$actor->can(FilesDrivePrincipal::READ)) {
            return [];
        }
        try {
            return $this->transaction->run($this->database->connection('pgsql'), $scope, function (Connection $db) use ($scope, $actor, $drive, $after, $limit): array {
                $nodes = $this->candidates($db, $actor, $drive);
                if ($after !== null) {
                    $nodes->where('n.id', '>', $after);
                }
                $ids = $nodes->orderBy('n.id')->limit($limit)->pluck('n.id')->all();
                $actor->assertCurrent($db);

                return $ids;
            });
        } catch (AuthorizationException|AccessDeniedHttpException|NotFoundHttpException) {
            return [];
        }
    }
}
