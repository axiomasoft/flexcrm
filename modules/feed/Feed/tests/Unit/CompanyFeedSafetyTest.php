<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexCrm\Modules\Feed\Application\Actions\AcknowledgeAnnouncementAction;
use FlexCrm\Modules\Feed\Application\Ports\AnnouncementTargets;
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Application\Ports\FeedEvents;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Application\Ports\PollKeyCipher;
use FlexCrm\Modules\Feed\Application\Ports\Polls;
use FlexCrm\Modules\Feed\Application\Ports\ReminderWakeup;
use FlexCrm\Modules\Feed\Application\Services\AnnouncementReminders;
use FlexCrm\Modules\Feed\Application\Services\PollService;
use FlexCrm\Modules\Feed\Contracts\CompanyFeedStore;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Contracts\PollDefinition;
use FlexCrm\Modules\Feed\Domain\AckReminder;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Domain\FeedCursor;
use FlexCrm\Modules\Feed\Infrastructure\Wire\FeedWireClient;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class CompanyFeedSafetyTest extends TestCase
{
    public function testFeedWireClientUsesCompanyClaimsAndContextSignature(): void
    {
        $client = FeedWireClient::fromEnvironment($this->createStub(DatabaseManager::class));
        $headers = (new \ReflectionProperty($client, 'headers'))->getValue($client);
        self::assertSame('feed', $headers->localCell);
        self::assertSame('FlexCrm-Context-Sig', $headers->signature());
        self::assertSame('company_id', $headers->scopeIdClaim);
        self::assertSame('company_mode', $headers->scopeModeClaim);
    }

    /** @return iterable<string,array{int}> */
    public static function invalidAnonymityFloors(): iterable
    {
        yield 'three' => [3];
        yield 'four' => [4];
    }

    #[DataProvider('invalidAnonymityFloors')]
    public function testAnonymousPollRejectsLowerFloor(int $floor): void
    {
        try {
            $this->poll($floor, 2);
            $this->fail('Expected DomainProblem for anonymity floor below 5.');
        } catch (DomainProblem $problem) {
            $this->assertSame('feed.invalid_poll_anonymity_minimum', $problem->errorCode);
        }
    }

    public function testPollPlanCapsAndEnterpriseCeiling(): void
    {
        $enterprise = $this->poll(5, 50);
        $enterprise->enforceLimit('50');
        $this->assertCount(50, $enterprise->options);

        try {
            $this->poll(5, 21)->enforceLimit('20');
            $this->fail('Expected DomainProblem for poll options quota.');
        } catch (DomainProblem $problem) {
            $this->assertSame('feed.poll_options_quota_exceeded', $problem->errorCode);
        }
    }

    public function testOnlyAnnouncementsCanRequireAcknowledgement(): void
    {
        try {
            new FeedPost(Uuid::uuid7()->toString(), 'post', 'Notice', null, 'company.feed', Uuid::uuid7()->toString(), null, true);
            $this->fail('Expected DomainProblem for non-announcement requiresAck.');
        } catch (DomainProblem $problem) {
            $this->assertSame('feed.requires_ack_invalid_kind', $problem->errorCode);
        }
    }

    public function testPollSuppressesResultsForOwnerBelowThreshold(): void
    {
        $polls = $this->createMock(Polls::class);
        $access = $this->access();
        $polls->method('find')->willReturn([
            'anonymous' => true, 'multiple' => false, 'changeable' => true,
            'open' => true, 'total' => 4, 'minimum' => 5, 'company_id' => $access->scope->scopeId,
        ]);
        $polls->expects($this->never())->method('tally');
        $service = new PollService($this->transaction(), $this->createStub(CompanyFeedStore::class), $polls,
            $this->createStub(FeedEvents::class), $this->createStub(FeedEntitlements::class), $this->createStub(PollKeyCipher::class));

        $this->assertSame(['results_suppressed' => true, 'vote_count' => null, 'options' => null],
            $service->results($access, Uuid::uuid7()->toString()));
    }

    public function testPollVoteRequiresTheVoteCapabilityBeforeTransaction(): void
    {
        $transaction = $this->createMock(FeedTransaction::class);
        $transaction->expects($this->never())->method('run');
        $service = new PollService($transaction, $this->createStub(CompanyFeedStore::class), $this->createStub(Polls::class),
            $this->createStub(FeedEvents::class), $this->createStub(FeedEntitlements::class), $this->createStub(PollKeyCipher::class));
        $author = new FeedAccess($this->access()->scope, ['soc.post.create']);
        try {
            $service->vote($author, Uuid::uuid7()->toString(), [Uuid::uuid7()->toString()]);
            $this->fail('Expected DomainProblem for missing vote capability.');
        } catch (DomainProblem $problem) {
            $this->assertSame('feed.access_denied', $problem->errorCode);
        }
    }

    public function testAcknowledgementEmitsOnlyForNewRow(): void
    {
        $targets = $this->createMock(AnnouncementTargets::class);
        $events = $this->createMock(FeedEvents::class);
        $action = new AcknowledgeAnnouncementAction($this->transaction(), $targets, $events, $this->createStub(FeedEntitlements::class));
        $access = $this->access();
        $post = Uuid::uuid7()->toString();
        $at = '2026-06-03 12:00:00+00';
        $targets->expects($this->exactly(2))->method('acknowledge')->with($post, $access->scope->actorId)->willReturn(
            ['acknowledged_at' => $at, 'newly_acknowledged' => true],
            ['acknowledged_at' => $at, 'newly_acknowledged' => false],
        );
        $events->expects($this->once())->method('acknowledged')->with($access, $post, $at);

        $this->assertTrue($action->handle($access, $post)['newly_acknowledged']);
        $this->assertFalse($action->handle($access, $post)['newly_acknowledged']);
    }

    public function testReminderWireUsesPersistedOperationIdsOutsideTransaction(): void
    {
        $transaction = $this->transaction();
        $targets = $this->createMock(AnnouncementTargets::class);
        $wire = $this->createMock(ReminderWakeup::class);
        $access = $this->access();
        $post = Uuid::uuid7()->toString();
        $operationIds = [Uuid::uuid7()->toString(), Uuid::uuid7()->toString(), Uuid::uuid7()->toString()];
        $targets->method('reminderSchedule')->willReturn([
            'published_at' => '2026-06-03 00:00:00+00', 'scheduled_mask' => 1, 'operation_ids' => $operationIds,
        ]);
        $targets->expects($this->once())->method('markScheduled')->with($post, 3, $access->scope->actorId);
        $observed = [];
        $wire->expects($this->exactly(2))->method('schedule')->willReturnCallback(
            function (FeedAccess $sameAccess, string $samePost, int $count, string $operation, DateTimeImmutable $due)
                use ($transaction, $access, $post, &$observed): bool {
                $this->assertFalse($transaction->open);
                $this->assertSame($access, $sameAccess);
                $this->assertSame($post, $samePost);
                $observed[] = [$operation, $due->format(DATE_ATOM)];

                return $count === 3;
            },
        );
        $service = new AnnouncementReminders($transaction, $targets, $wire, $this->createStub(FeedEntitlements::class));

        $this->assertFalse($service->dispatch($access, $post));
        $this->assertSame([
            [$operationIds[1], '2026-06-06T00:00:00+00:00'],
            [$operationIds[2], '2026-06-10T00:00:00+00:00'],
        ], $observed);
        $this->assertSame(5, Uuid::fromString(AckReminder::sourceId($post, 1))->getFields()->getVersion());
        $this->assertNotSame(AckReminder::sourceId($post, 1), AckReminder::sourceId($post, 2));
    }

    public function testCursorRetainsMicrosecondsAndTieBreaker(): void
    {
        $id = Uuid::uuid7()->toString();
        $decoded = FeedCursor::decode(FeedCursor::encode('2026-06-03 12:00:00.001234+00', $id));
        $this->assertSame('2026-06-03T12:00:00.001234+00:00', $decoded->timestamp);
        $this->assertSame($id, $decoded->id);
    }

    private function poll(int $minimum, int $optionCount): PollDefinition
    {
        return new PollDefinition(Uuid::uuid7()->toString(), 'Choose one',
            array_map(static fn (int $number): string => 'Choice '.$number, range(1, $optionCount)),
            true, false, true, $minimum, new DateTimeImmutable('+1 day'));
    }

    private function access(): FeedAccess
    {
        $company = Uuid::uuid7()->toString();
        $scope = new ScopeContext('flexcrm', Uuid::uuid7()->toString(), 'v1', $company, ScopeMode::Scoped, [$company],
            Uuid::uuid7()->toString(), Uuid::uuid7()->toString(), SchemaSearchPath::from(['social', 'ext', 'pg_temp']),
            activeRoleSlug: 'company_owner', scopeGucNoun: 'company', binding: new TenantBindingExpectation('resource', 'v1'));

        return new FeedAccess($scope, ['soc.post.publish_company', 'soc.post.acknowledge']);
    }

    private function transaction(): TestFeedTransaction
    {
        return new TestFeedTransaction();
    }
}

final class TestFeedTransaction implements FeedTransaction
{
    public bool $open = false;

    public function run(ScopeContext $scope, \Closure $work): mixed
    {
        $this->open = true;
        try {
            return $work();
        } finally {
            $this->open = false;
        }
    }
}
