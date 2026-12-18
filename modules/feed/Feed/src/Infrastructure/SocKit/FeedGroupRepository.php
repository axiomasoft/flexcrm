<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Feed\Application\Dto\{EnsureProjectFeedGroupInput, EnsureProjectFeedGroupOutput};
use FlexCrm\Modules\Feed\Application\Ports\FeedIdGenerator;
use FlexCrm\Modules\Feed\Contracts\{FeedContext, FeedGroupStorage};
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\{FeedDatabase, PgProjectGroupScopeRepository};
use Illuminate\Database\QueryException;
use Ramsey\Uuid\Uuid;
use SocKit\Groups\Internal\GroupIdentity;
use SocKit\Groups\Internal\MemberIdentity;
use SocKit\Panels\Data\PanelId;
use SocKit\Support\Data\ActorRef;
use SocKit\Support\Data\HostEntityRef;
use SocKit\Support\Data\InstallationRef;
use SocKit\Surfaces\Data\Incarnation;
use SocKit\Surfaces\Data\SurfaceKindId;
use SocKit\Surfaces\Data\SurfaceRef;

final readonly class FeedGroupRepository implements FeedGroupStorage
{
    public function __construct(
        private FeedDatabase $database,
        private PgProjectGroupScopeRepository $projects,
        private FeedIdGenerator $ids,
        private StateMachineSqlGuard $guard,
    ) {}

    public function ensureProject(FeedAccess $access, EnsureProjectFeedGroupInput $input, ?string $limit): EnsureProjectFeedGroupOutput
    {
        $access->require('wire.feed.ensure_group');
        $group = $this->projects->lockEnsure($access, $input->projectId);
        $created = $group === null;
        if ($created) {
            $group = $this->ids->nextId();
            $this->create($access, $group, trim($input->name), $limit);
            foreach ($input->initialMemberIds as $actor) {
                if ($actor !== $access->actorId()) {
                    $this->addMember($group, $actor);
                }
            }
        }
        $this->projects->bind($access, $input->projectId, $group, $input->aclEpoch);

        return new EnsureProjectFeedGroupOutput($group, $input->projectId, $created);
    }

    public function create(FeedContext $access, string $groupId, string $name, ?string $limit): void
    {
        $companyId = $access->companyId();
        if ($companyId === null || $access->isHoldingAll()) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_group_scope', 'Feed group requires a single company scope.');
        }
        $db = $this->database->connection();
        try {
            $newCount = $db->scalar("SELECT access.consume_entity_quota_v1('soc.group.create', 'soc.groups.active', 1, ?::numeric)",
                [$limit], false);
        } catch (QueryException $e) {
            $state = (string) ($e->errorInfo[0] ?? $e->getCode());
            if ($state === 'P0001' && str_contains($e->getMessage(), 'quota_exceeded')) {
                throw new DomainProblem(ProblemCategory::EntitlementRequired, 'feed.groups_quota_exceeded', 'Feed groups quota exceeded.');
            }
            if ($state === '55P03') {
                throw new DomainProblem(ProblemCategory::Conflict, 'feed.group_quota_contention', 'Feed group quota contention.');
            }
            throw $e;
        }
        if (!is_string($newCount) && !is_int($newCount)) {
            throw new \RuntimeException('Group quota consumption did not return a counter.');
        }
        $surface = new SurfaceRef(
            new PanelId(FeedPanelProvider::ID),
            new SurfaceKindId('flexcrm.group-feed'),
            new HostEntityRef('group', $companyId.':'.$groupId),
            new Incarnation(1),
        );
        $group = new GroupIdentity(new InstallationRef($access->accountId()), $surface);
        $now = $db->raw('statement_timestamp()');
        $db->table('feed.sck_groups')->insert($group->columns() + [
            'id' => $groupId, 'surface_digest' => $group->digest(), 'name' => $name, 'visibility' => 'private',
            'join_policy' => 'invite', 'revision' => 1, 'membership_generation' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $member = new MemberIdentity($groupId, new ActorRef('user', $access->actorId()));
        $db->table('feed.sck_group_members')->insert($member->columns() + [
            'id' => Uuid::uuid7()->toString(), 'actor_digest' => $member->digest(), 'state' => 'active',
            'role' => 'owner', 'revision' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function list(FeedContext $access, ?string $cursor, int $limit): array
    {
        $db = $this->database->connection();
        if (!$access instanceof FeedAccess || $access->scope->scopeMode !== ScopeMode::Scoped) {
            return [];
        }
        $bindings = [$access->accountId(), $access->companyId(), 'user:'.$access->actorId(), $access->companyId()];
        $cursorSql = '';
        if ($cursor !== null) {
            $cursorSql = 'AND g.id > ?::uuid';
            $bindings[] = $cursor;
        }
        $bindings[] = $limit;

        $rows = $db->select(<<<SQL
            SELECT g.id::text AS group_id, g.name, count(m.id)::int AS member_count
            FROM feed.sck_groups g
            LEFT JOIN feed.sck_group_members m ON m.group_id = g.id AND m.state = 'active'
            WHERE g.installation = ? AND g.host_type = 'group' AND g.host_key = ? || ':' || g.id::text
              AND EXISTS (SELECT FROM feed.sck_group_members mine WHERE mine.group_id = g.id
                    AND mine.actor_ref = ? AND mine.state = 'active')
              AND NOT EXISTS (SELECT FROM feed.project_group_scopes s WHERE s.company_id = ? AND s.group_id = g.id)
              {$cursorSql}
            GROUP BY g.id, g.name
            ORDER BY g.id ASC
            LIMIT ?
            SQL, $bindings, false);

        return array_map(static fn (object $row): array => [
            'group_id' => (string) $row->group_id,
            'name' => (string) $row->name,
            'member_count' => (int) $row->member_count,
        ], $rows);
    }

    public function manageMember(FeedContext $access, string $groupId, string $memberUserId, string $action): string
    {
        $db = $this->database->connection();
        if (!$access instanceof FeedAccess || $access->scope->scopeMode !== ScopeMode::Scoped
            || ($member = $this->projects->membership($access, $groupId, true)) === null || $member->project_id !== null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.group_membership_denied', 'Membership change unavailable.');
        }
        $access->require('soc.group.manage');
        $existing = $db->table('feed.sck_group_members')
            ->where('group_id', $groupId)->where('actor_ref', 'user:'.$memberUserId)
            ->lock('FOR NO KEY UPDATE NOWAIT')->first();
        if ($existing === null && $action === 'add') {
            $this->addMember($groupId, $memberUserId);
        } elseif ($existing !== null && $existing->role !== 'owner') {
            $state = $action === 'remove' ? 'left' : 'active';
            if ($existing->state !== $state) {
                $this->guard->runGuarded('feed.group.membership', ['feed.sck_group_members'],
                    static fn () => $db->table('feed.sck_group_members')->where('id', $existing->id)->update([
                        'state' => $state, 'revision' => $existing->revision + 1, 'updated_at' => $db->raw('statement_timestamp()'),
                    ]), $db);
            }
        } elseif ($existing?->role === 'owner' && $action === 'remove') {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.owner_required', 'Cannot remove group owner.');
        }

        return $action === 'remove' ? 'removed' : 'active';
    }

    private function addMember(string $groupId, string $memberUserId): void
    {
        $db = $this->database->connection();
        $now = $db->raw('statement_timestamp()');
        $member = new MemberIdentity($groupId, new ActorRef('user', $memberUserId));
        $db->table('feed.sck_group_members')->insert($member->columns() + [
            'id' => Uuid::uuid7()->toString(), 'actor_digest' => $member->digest(), 'state' => 'active',
            'role' => 'member', 'revision' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}
