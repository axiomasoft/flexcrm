<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Contracts\FeedContext;
use FlexCrm\Modules\Feed\Contracts\FeedGroupStoragePort;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\FeedDatabase;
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

final readonly class FeedGroupRepository implements FeedGroupStoragePort
{
    public function __construct(private FeedDatabase $database) {}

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
        $db->table('social.sck_groups')->insert($group->columns() + [
            'id' => $groupId, 'surface_digest' => $group->digest(), 'name' => $name, 'visibility' => 'private',
            'join_policy' => 'invite', 'revision' => 1, 'membership_generation' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $member = new MemberIdentity($groupId, new ActorRef('user', $access->actorId()));
        $db->table('social.sck_group_members')->insert($member->columns() + [
            'id' => Uuid::uuid7()->toString(), 'actor_digest' => $member->digest(), 'state' => 'active',
            'role' => 'owner', 'revision' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}
