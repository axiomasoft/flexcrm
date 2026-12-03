<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAuthorityResolver;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntitySubscriptions;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussionSyncService;
use FlexCrm\Modules\Messenger\Domain\Entities\DiscussionBindingState;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityChannel;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Tests\Support\AccessFixture as Fixture;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/Support/AccessFixture.php';

final class EntityDiscussion4StateMachineTest extends TestCase
{
    private const string DEAL = '00000000-0000-7000-8000-0000000000d1';

    /** @var array<string, array{state: DiscussionBindingState, last_acl_version: int}> */
    private array $bindings = [];

    /** @var array<string, array{visible: bool, allowed_actions: list<string>, acl_version: ?int, lifecycle_state: ?string}> */
    private array $authorityDecisions = [];

    public function test_transitions_active_suspended_and_recovery(): void
    {
        // Pure state machine.
        $active = DiscussionBindingState::Active;
        $byRole = $active->deny(hasActiveRole: false, hasAppSeat: true, explicitRevocation: false);
        self::assertSame(DiscussionBindingState::SuspendedByRole, $byRole);
        self::assertSame(DiscussionBindingState::SuspendedByRole, $byRole->recover(true, 4, 5), 'Stale acl_version must not restore.');
        self::assertSame(DiscussionBindingState::SuspendedByRole, $byRole->recover(false, 9, 5), 'A hidden decision must not restore.');
        self::assertSame(DiscussionBindingState::Active, $byRole->recover(true, 5, 5));

        $bySeat = $active->deny(hasActiveRole: true, hasAppSeat: false, explicitRevocation: false);
        self::assertSame(DiscussionBindingState::SuspendedBySeat, $bySeat);
        self::assertSame(DiscussionBindingState::Active, $bySeat->recover(true, 6, 6));

        self::assertSame(DiscussionBindingState::Revoked, $active->deny(true, true, explicitRevocation: true));
        self::assertTrue(DiscussionBindingState::Active->allowsAccess());
        foreach ([DiscussionBindingState::SuspendedByRole, DiscussionBindingState::SuspendedBySeat, DiscussionBindingState::Revoked] as $blocked) {
            self::assertFalse($blocked->allowsAccess());
        }

        // Event-driven transitions through the sync service, without re-creating the binding.
        $service = $this->service();
        $access = Fixture::access();
        $scope = $access->scope;
        $this->bindings[Fixture::CHANNEL.'|'.Fixture::ACTOR] = ['state' => DiscussionBindingState::Active, 'last_acl_version' => 3];
        $this->bindings[Fixture::CHANNEL.'|'.Fixture::RECIPIENT] = ['state' => DiscussionBindingState::Active, 'last_acl_version' => 3];

        $states = $service->consume(EntityDiscussionSyncService::EVENT_ACL_CHANGED, [
            'company_id' => Fixture::COMPANY_A,
            'entity_type' => 'sales.deal',
            'entity_id' => self::DEAL,
            'acl_version' => 5,
            'principals' => [
                ['user_id' => Fixture::ACTOR, 'change' => 'active_role_missing'],
                ['user_id' => Fixture::RECIPIENT, 'change' => 'app_seat_missing'],
            ],
        ], $scope);
        self::assertSame([Fixture::ACTOR => 'suspended_by_role', Fixture::RECIPIENT => 'suspended_by_seat'], $states);

        // A stale event (acl_version < last_acl_version) is ignored.
        $stale = $service->onAclChanged($scope, [
            'company_id' => Fixture::COMPANY_A, 'entity_type' => 'sales.deal', 'entity_id' => self::DEAL, 'acl_version' => 4,
            'principals' => [['user_id' => Fixture::ACTOR, 'change' => 'participant_removed']],
        ]);
        self::assertSame([Fixture::ACTOR => 'suspended_by_role'], $stale);

        // Recovery via resolve_access_batch with acl_version >= last_acl_version: suspended_by_role -> active.
        $this->authorityDecisions['sales.deal:'.self::DEAL] = ['visible' => true, 'allowed_actions' => ['view', 'comment'], 'acl_version' => 5, 'lifecycle_state' => 'open'];
        $deal = new EntityReference('deal', self::DEAL);
        self::assertSame([$deal->key() => 'active'], $service->reconcileAccess($access, [$deal], hasAppSeat: true));
        self::assertSame(DiscussionBindingState::Active, $this->bindings[Fixture::CHANNEL.'|'.Fixture::ACTOR]['state']);
        self::assertSame(5, $this->bindings[Fixture::CHANNEL.'|'.Fixture::ACTOR]['last_acl_version']);

        // A hidden decision suspends again (reversibly), never revokes.
        $this->authorityDecisions['sales.deal:'.self::DEAL] = ['visible' => false, 'allowed_actions' => [], 'acl_version' => null, 'lifecycle_state' => null];
        self::assertSame([$deal->key() => 'suspended_by_seat'], $service->reconcileAccess($access, [$deal], hasAppSeat: false));

        // Seat granted again + visible -> active.
        $this->authorityDecisions['sales.deal:'.self::DEAL] = ['visible' => true, 'allowed_actions' => ['view'], 'acl_version' => 6, 'lifecycle_state' => 'open'];
        self::assertSame([$deal->key() => 'active'], $service->reconcileAccess($access, [$deal], hasAppSeat: true));

        // Even if a response reports visible: true, missing AppSeat or missing 'view' action suspends (never recovers).
        self::assertSame([$deal->key() => 'suspended_by_seat'], $service->reconcileAccess($access, [$deal], hasAppSeat: false));
        $this->authorityDecisions['sales.deal:'.self::DEAL] = ['visible' => true, 'allowed_actions' => [], 'acl_version' => 7, 'lifecycle_state' => 'open'];
        self::assertSame([$deal->key() => 'suspended_by_role'], $service->reconcileAccess($access, [$deal], hasAppSeat: true));

        // Explicit removal revokes.
        $revoked = $service->onAclChanged($scope, [
            'company_id' => Fixture::COMPANY_A, 'entity_type' => 'sales.deal', 'entity_id' => self::DEAL, 'acl_version' => 7,
            'principals' => [['user_id' => Fixture::ACTOR, 'change' => 'participant_removed']],
        ]);
        self::assertSame([Fixture::ACTOR => 'revoked'], $revoked);
    }

    public function test_revoked_cannot_auto_recover_and_merged_forbids_post(): void
    {
        $revoked = DiscussionBindingState::Revoked;
        self::assertSame(DiscussionBindingState::Revoked, $revoked->recover(true, 100, 1));
        self::assertSame(DiscussionBindingState::Revoked, $revoked->deny(false, false, false));
        self::assertFalse($revoked->canTransitionTo(DiscussionBindingState::Active));
        self::assertFalse($revoked->canTransitionTo(DiscussionBindingState::SuspendedByRole));
        self::assertTrue($revoked->canTransitionTo(DiscussionBindingState::Active, explicitReinstatement: true));
        try {
            $unused = $revoked->transitionTo(DiscussionBindingState::Active);
            self::fail('revoked must not auto-recover: '.$unused->value);
        } catch (DomainProblem $problem) {
            self::assertSame('messenger.binding_transition_forbidden', $problem->errorCode);
        }

        // acl_changed "access_restored" and a visible resolve_access_batch never re-activate a revoked binding.
        $service = $this->service();
        $access = Fixture::access();
        $this->bindings[Fixture::CHANNEL.'|'.Fixture::ACTOR] = ['state' => DiscussionBindingState::Revoked, 'last_acl_version' => 2];
        $restored = $service->onAclChanged($access->scope, [
            'company_id' => Fixture::COMPANY_A, 'entity_type' => 'sales.deal', 'entity_id' => self::DEAL, 'acl_version' => 9,
            'principals' => [['user_id' => Fixture::ACTOR, 'change' => 'access_restored']],
        ]);
        self::assertSame([Fixture::ACTOR => 'revoked'], $restored);

        $this->authorityDecisions['sales.deal:'.self::DEAL] = ['visible' => true, 'allowed_actions' => ['view'], 'acl_version' => 9, 'lifecycle_state' => 'open'];
        $deal = new EntityReference('deal', self::DEAL);
        self::assertSame([$deal->key() => 'revoked'], $service->reconcileAccess($access, [$deal], hasAppSeat: true));
        self::assertSame(DiscussionBindingState::Revoked, $this->bindings[Fixture::CHANNEL.'|'.Fixture::ACTOR]['state']);

        // read_only_merged rejects posting.
        $merged = new EntityChannel(Fixture::CHANNEL, 3, 'active', 10, DiscussionBindingState::CHANNEL_MODE_READ_ONLY_MERGED, 'sales.deal', '00000000-0000-7000-8000-0000000000d2');
        self::assertTrue($merged->isReadOnlyMerged());
        self::assertSame(['type' => 'sales.deal', 'id' => '00000000-0000-7000-8000-0000000000d2'], $merged->mergedInto());
        foreach ([static fn () => $merged->requireActive(), static fn () => $merged->requireVersion(3), static fn () => DiscussionBindingState::assertChannelWritable('read_only_merged')] as $write) {
            try {
                $write();
                self::fail('A read_only_merged channel must reject writes.');
            } catch (DomainProblem $problem) {
                self::assertSame('messenger.channel_read_only_merged', $problem->errorCode);
                self::assertSame(409, $problem->httpStatus());
            }
        }
        (new EntityChannel(Fixture::CHANNEL, 3, 'active'))->requireActive();

        try {
            $invalid = new EntityChannel(Fixture::CHANNEL, 3, 'active', 0, DiscussionBindingState::CHANNEL_MODE_READ_ONLY_MERGED);
            self::fail('A merged channel without a merge target is invalid: '.$invalid->channelId);
        } catch (DomainProblem $problem) {
            self::assertSame('messenger.invalid_channel_mode', $problem->errorCode);
        }
    }

    private function service(): EntityDiscussionSyncService
    {
        $transactions = new class implements MessengerTransaction {
            public function run(ScopeContext $scope, Closure $work): mixed
            {
                return $work();
            }
        };
        $channels = $this->createStub(EntityChannelRepository::class);
        $channels->method('find')->willReturnCallback(static fn (string $company, EntityReference $entity): ?EntityChannel =>
            $company === Fixture::COMPANY_A && $entity->id === self::DEAL ? new EntityChannel(Fixture::CHANNEL, 3, 'active') : null);

        $bindings = &$this->bindings;
        $subscriptions = new class($bindings) implements EntitySubscriptions {
            /** @var array<string, array{state: DiscussionBindingState, last_acl_version: int}> */
            private array $bindings;

            /** @param array<string, array{state: DiscussionBindingState, last_acl_version: int}> $bindings */
            public function __construct(array &$bindings)
            {
                $this->bindings = &$bindings;
            }

            public function seed(string $company, EntityChannel $channel, array $subscribers): void {}

            public function subscribe(string $company, EntityChannel $channel, string $user, string $reason = 'manual'): void {}

            public function bindingState(string $company, EntityChannel $channel, string $user): ?DiscussionBindingState
            {
                return $this->binding($company, $channel, $user)['state'] ?? null;
            }

            public function binding(string $company, EntityChannel $channel, string $user): ?array
            {
                return $this->bindings[$channel->channelId.'|'.$user] ?? null;
            }

            public function transitionBinding(string $company, EntityChannel $channel, string $user, DiscussionBindingState $from, DiscussionBindingState $to, int $aclVersion): bool
            {
                $key = $channel->channelId.'|'.$user;
                $row = $this->bindings[$key] ?? null;
                if ($row === null || $row['state'] !== $from || $row['last_acl_version'] > $aclVersion) {
                    return false;
                }
                $this->bindings[$key] = ['state' => $to, 'last_acl_version' => max($row['last_acl_version'], $aclVersion)];

                return true;
            }

            public function badgeRows(MessengerAccess $access): array
            {
                return [];
            }
        };

        $decisions = &$this->authorityDecisions;
        $authority = new class($decisions) implements EntityAuthorityResolver {
            /** @var array<string, array{visible: bool, allowed_actions: list<string>, acl_version: ?int, lifecycle_state: ?string}> */
            private array $decisions;

            /** @param array<string, array{visible: bool, allowed_actions: list<string>, acl_version: ?int, lifecycle_state: ?string}> $decisions */
            public function __construct(array &$decisions)
            {
                $this->decisions = &$decisions;
            }

            public function resolveAccessBatch(MessengerAccess $access, string $purpose, array $refs, int $parentRemainingMs): array
            {
                $out = [];
                foreach ($refs as $ref) {
                    $key = $ref['type'].':'.$ref['id'];
                    if (isset($this->decisions[$key])) {
                        $out[$key] = $this->decisions[$key];
                    }
                }

                return $out;
            }
        };

        return new EntityDiscussionSyncService($transactions, $channels, $subscriptions, $authority);
    }
}
