<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\MentionFanOutJob;
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\SearchMessagesHandler;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclCache;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityCapabilityVerifier;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityMessageSearch;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntitySubscriptions;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionNotifications;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionRecipientDirectory;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions\CrmEntityChannelPolicy;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityAccessDecision;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityChannel;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Tests\Support\AccessFixture as Fixture;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/Support/AccessFixture.php';

final class EntityDiscussionsTest extends TestCase
{
    public function testL1MissFallsThroughToRoleScopedCachedDecision(): void
    {
        $authority = $this->createMock(EntityAclAuthority::class);
        $authority->expects(self::never())->method('evaluate');
        $cache = $this->createMock(EntityAclCache::class);
        $cache->method('epochs')->willReturn([3, 5]);
        $cache->expects(self::once())->method('decision')->with(Fixture::access(), self::entity(), 3, 5, 5)->willReturn(true);
        $capability = $this->createMock(EntityCapabilityVerifier::class);
        $capability->expects(self::once())->method('allows')->with('stale', Fixture::access(), self::entity(), 3, 5)->willReturn(false);
        $policy = new CrmEntityChannelPolicy($authority, $cache, $capability);

        self::assertTrue($policy->authorize(Fixture::access(), self::entity(), new EntityChannel(Fixture::CHANNEL, 5, 'active'), 'stale')->allowed);
    }

    public function testExpiredOrRotatedDecisionFallsThroughToLiveDenial(): void
    {
        $authority = $this->createMock(EntityAclAuthority::class);
        $authority->expects(self::once())->method('evaluate')->willReturn(new EntityAccessDecision(false));
        $cache = $this->createMock(EntityAclCache::class);
        $cache->method('epochs')->willReturn([3, 4]);
        $cache->expects(self::never())->method('decision');
        $capability = $this->createMock(EntityCapabilityVerifier::class);
        $capability->expects(self::never())->method('allows');
        $policy = new CrmEntityChannelPolicy($authority, $cache, $capability);

        try {
            $policy->authorize(Fixture::access(), self::entity(), new EntityChannel(Fixture::CHANNEL, 5, 'active'), 'expired');
            self::fail('Expired decision was not denied.');
        } catch (DomainProblem $problem) {
            self::assertSame('messenger.entity_access_denied', $problem->errorCode);
        }
    }

    public function testSwitchingRolesCannotReuseThePreviousRoleDecision(): void
    {
        $manager = Fixture::access();
        $scope = $manager->scope;
        $switched = new MessengerAccess(new ScopeContext(
            'flexcrm', $scope->accountId, $scope->incarnation, $scope->scopeId, $scope->scopeMode, $scope->visibleScopeIds,
            $scope->actorId, Fixture::ATTACHMENT, $scope->searchPath, scopeGucNoun: 'company', binding: $scope->binding,
        ), false, []);
        $cache = $this->createStub(EntityAclCache::class);
        $cache->method('epochs')->willReturn([3, 5]);
        $cache->method('decision')->willReturnCallback(static fn (MessengerAccess $access): ?bool =>
            $access->scope->activeRoleId === Fixture::ROLE ? true : null);
        $authority = $this->createMock(EntityAclAuthority::class);
        $authority->expects(self::once())->method('evaluate')->with($switched, self::entity(), false)
            ->willReturn(new EntityAccessDecision(false));
        $policy = new CrmEntityChannelPolicy($authority, $cache, $this->createStub(EntityCapabilityVerifier::class));
        $channel = new EntityChannel(Fixture::CHANNEL, 5, 'active');
        self::assertTrue($policy->authorize($manager, self::entity(), $channel, null)->allowed);

        try {
            $policy->authorize($switched, self::entity(), $channel, null);
            self::fail('The switched role could read the channel.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
        }
    }

    public function testArchivedAuthorityDecisionDoesNotPopulateTheAllowCache(): void
    {
        $authority = $this->createStub(EntityAclAuthority::class);
        $authority->method('evaluate')->willReturn(new EntityAccessDecision(true, true));
        $cache = $this->createMock(EntityAclCache::class);
        $cache->method('epochs')->willReturn([1, 1]);
        $cache->expects(self::never())->method('storeDecision');
        $policy = new CrmEntityChannelPolicy($authority, $cache, $this->createStub(EntityCapabilityVerifier::class));

        try {
            $policy->authorize(Fixture::access(), self::entity(), new EntityChannel(Fixture::CHANNEL, 1, 'active'), null);
            self::fail('The archived entity was accessible.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('messenger.entity_archived', $problem->errorCode);
        }
    }

    public function testLocalAuthorityDeadlineFailsClosedEvenIfTheLateResponseAllows(): void
    {
        $authority = $this->createStub(EntityAclAuthority::class);
        $authority->method('evaluate')->willReturnCallback(static function (): EntityAccessDecision {
            usleep(160_000);

            return new EntityAccessDecision(true, false);
        });
        $policy = new CrmEntityChannelPolicy($authority, $this->createStub(EntityAclCache::class), $this->createStub(EntityCapabilityVerifier::class));

        try {
            $policy->authorize(Fixture::access(), self::entity(), null, null);
            self::fail('A late ALLOW was accepted.');
        } catch (DomainProblem $problem) {
            self::assertSame(503, $problem->httpStatus());
            self::assertSame('messenger.acl_authority_unavailable', $problem->errorCode);
        }
    }

    public function testOnlyLiveAllowedCandidatesCanReachHeadlineGeneration(): void
    {
        $access = Fixture::access();
        $allowed = self::entity();
        $denied = new EntityReference('deal', Fixture::ATTACHMENT);
        $store = $this->createMock(EntityMessageSearch::class);
        $store->expects(self::once())->method('candidates')->with($access, 'contract', 8)->willReturn([
            (object) ['entity_type' => $denied->type, 'entity_id' => $denied->id, 'acl_version' => 3, 'message_id' => Fixture::MESSAGE],
            (object) ['entity_type' => $allowed->type, 'entity_id' => $allowed->id, 'acl_version' => 2, 'message_id' => Fixture::CHANNEL],
        ]);
        $authority = $this->createMock(EntityAclAuthority::class);
        $checked = false;
        $authority->expects(self::once())->method('checkBatch')->with($access, [$denied, $allowed])->willReturnCallback(
            static function () use (&$checked, $allowed, $denied): array {
                $checked = true;

                return [$allowed->key() => true, $denied->key() => false];
            },
        );
        $store->expects(self::once())->method('headlines')->with($access, 'contract', [
            ['message_id' => Fixture::CHANNEL, 'acl_version' => 2, 'rank' => 1],
        ], 2)->willReturnCallback(static function () use (&$checked): array {
            self::assertTrue($checked);

            return ['permitted article'];
        });

        self::assertSame(['permitted article'], (new SearchMessagesHandler($this->hygiene(), $this->transactions(), $store, $authority))
            ->handle($access, 'contract', 2));
    }

    public function testDeniedMentionNotifiesOnlyTheAuthor(): void
    {
        $author = Fixture::access();
        $entity = self::entity();
        $directory = $this->createMock(MentionRecipientDirectory::class);
        $directory->expects(self::once())->method('accessFor')->with($author, Fixture::RECIPIENT)->willReturn(null);
        $authority = $this->createMock(EntityAclAuthority::class);
        $authority->expects(self::never())->method('checkBatch');
        $channels = $this->createStub(EntityChannelRepository::class);
        $channels->method('find')->willReturn(new EntityChannel(Fixture::CHANNEL, 2, 'active'));
        $subscriptions = $this->createMock(EntitySubscriptions::class);
        $subscriptions->expects(self::never())->method('subscribe');
        $notifications = $this->createMock(MentionNotifications::class);
        $notifications->expects(self::once())->method('notify')
            ->with($author, Fixture::ACTOR, Fixture::MESSAGE, 'comms.mention.no_access_warning');
        $job = new MentionFanOutJob($this->hygiene(), $directory, $authority, $this->transactions(), $channels, $subscriptions, $notifications);

        $job->handle($author, $entity, 2, Fixture::MESSAGE, [Fixture::RECIPIENT, Fixture::RECIPIENT]);
    }

    private static function entity(): EntityReference
    {
        return new EntityReference('deal', Fixture::COMPANY_B);
    }

    private function hygiene(): ConnectionHygiene
    {
        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);

        return new ConnectionHygiene($db);
    }

    private function transactions(): MessengerTransaction
    {
        $transaction = $this->createStub(MessengerTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn (ScopeContext $scope, Closure $work): mixed => $work());

        return $transaction;
    }
}
