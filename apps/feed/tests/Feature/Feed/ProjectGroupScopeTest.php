<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Feed;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Feed\Contracts\FeedGroupStorage;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\FeedDatabase;
use FlexCrm\Modules\Feed\Tests\Integration\FeedPostgresFixture;
use Illuminate\Database\Connection;

require_once __DIR__.'/ProjectWireAdmissionTest.php';

final class ProjectGroupScopeTest extends ServiceComponentTestCase
{
    use ProjectWireFixture;

    public function testRacingSignedOwnersAndLostReplyConvergeOutsideTheFirstPage(): void
    {
        $database = $this->app->make(FeedDatabase::class);
        $database->run($this->owner->scope, function (Connection $db): void {
            $db->insert(<<<'SQL'
                WITH ids AS MATERIALIZED (SELECT uuidv7() AS id FROM generate_series(1, 101))
                INSERT INTO feed.sck_groups(id,installation,panel,host_type,host_key,surface_kind,surface_incarnation,
                    surface_digest,name,join_policy,revision,membership_generation,created_at,updated_at)
                SELECT id, ?, 'flexcrm.social', 'group', ? || ':' || id::text, 'flexcrm.group-feed', 1,
                    encode(sha256(convert_to(id::text,'UTF8')), 'hex'), 'Group', 'invite', 1, 1, now(), now()
                FROM ids
                SQL, [$this->owner->accountId(), $this->owner->companyId()]);
        });
        $first = FeedPostgresFixture::id();
        $second = FeedPostgresFixture::id();
        $contended = false;
        $db = $this->runtimeConnection();
        $db->beforeExecuting(function (string $sql) use ($second, &$contended): void {
            if (!$contended && str_contains($sql, 'SELECT group_id FROM feed.project_group_scopes')) {
                $contended = true;
                self::assertSame('409', $this->compete($second, $this->body));
            }
        });

        $created = $this->command($first, $this->body);
        self::assertTrue($contended);
        self::assertSame(200, $created->status);
        $group = $created->data->groupId;
        $retry = $this->command($first, $this->body);
        self::assertTrue($retry->replayed);
        self::assertEquals($created->data, $retry->data);
        $other = $this->command($second, $this->body);
        self::assertSame(200, $other->status);
        self::assertFalse($other->data->created);
        self::assertSame($group, $other->data->groupId);
        $member = $this->command(FeedPostgresFixture::id(), $this->body, claims: [
            'actor_id' => $this->body['initialMemberIds'][1], 'active_role_id' => FeedPostgresFixture::id(),
        ]);
        self::assertSame(200, $member->status);
        self::assertSame($group, $member->data->groupId);
        self::assertFalse($member->data->created);
        self::assertSame(409, $this->command($first, array_replace($this->body, ['name' => 'Changed']))->status);
        self::assertSame(409, $this->command(FeedPostgresFixture::id(), array_replace($this->body, ['aclEpoch' => 6]))->status);
        self::assertSame(402, $this->command(FeedPostgresFixture::id(),
            array_replace($this->body, ['projectId' => FeedPostgresFixture::id()]))->status);

        $database->run($this->owner->scope, function (Connection $db) use ($group): void {
            self::assertSame(1, $db->table('feed.project_group_scopes')->count());
            self::assertSame(101, $db->table('feed.sck_groups')->where('id', '<', $group)->count());
            self::assertSame(102, $db->table('feed.sck_groups')->count());
            $roles = $db->table('feed.sck_group_members')->where('group_id', $group)->pluck('role', 'actor_ref')->all();
            self::assertCount(2, $roles);
            self::assertSame('owner', $roles['user:'.$this->owner->actorId()]);
            self::assertSame('member', $roles['user:'.$this->body['initialMemberIds'][1]]);
            $storage = $this->app->make(FeedGroupStorage::class);
            foreach (['add', 'remove'] as $action) {
                try {
                    $storage->manageMember($this->owner, $group, $this->body['initialMemberIds'][1], $action);
                    self::fail('Project membership changed through Feed.');
                } catch (DomainProblem $e) {
                    self::assertSame('feed.group_membership_denied', $e->errorCode);
                }
            }
        });
    }
}
