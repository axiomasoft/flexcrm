<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Tests\Unit;

use Flex\Kernel\Problem\DomainProblem;
use Flex\Runtime\Http\ProblemProjector;
use Flex\Runtime\Http\ProblemProjectorConfig;
use Flex\Wire\Signing\KeyRingInterface;
use Flex\Wire\Signing\WireHeaderConfig;
use Flex\Wire\Signing\WireKey;
use Flex\Wire\WireOutcome;
use Flex\Wire\WireProtocol;
use Flex\Wire\WireRequest;
use Flex\Wire\WireResponse;
use FlexCrm\Modules\EntityDirectory\Application\Queries\GetSummaryBatchInput;
use FlexCrm\Modules\EntityDirectory\Application\Queries\GetSummaryBatchQuery;
use FlexCrm\Modules\EntityDirectory\Application\Queries\ResolveAccessBatchInput;
use FlexCrm\Modules\EntityDirectory\Application\Queries\ResolveAccessBatchQuery;
use FlexCrm\Modules\EntityDirectory\Application\Services\EntityAuthorityService;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityAccessAdapter;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityTypeCatalogRepository;
use FlexCrm\Modules\EntityDirectory\Domain\Services\EntityTypeRegistry;
use FlexCrm\Modules\EntityDirectory\Presentation\Projection\EntitySummaryProjector;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use Flex\Sdk\Entity\EntityAccessDecision;
use Flex\Sdk\Entity\EntityAccessRequestItem;
use Flex\Sdk\Entity\EntityRef;
use Flex\Sdk\Entity\EntitySummaryItem;
use Flex\Sdk\Entity\EntityTypeContributor;
use Flex\Sdk\Entity\EntityTypeDescriptor;
use Flex\Sdk\Entity\EntityTypeKey;
use Flex\Sdk\Entity\RetentionProfile;
use Flex\Sdk\Operations\OperationContext;
use Flex\Sdk\ValueObjects\UuidV7;
use PHPUnit\Framework\TestCase;

final class EntityAuthorityAntiOracleTest extends TestCase
{
    private const int NOW_NS = 5_000_000_000_000;

    private const string ACCOUNT = '0194f3a0-0101-7000-8000-000000000001';

    private const string COMPANY = '0194f3a0-0102-7000-8000-000000000002';

    private const string FOREIGN_COMPANY = '0194f3a0-0109-7000-8000-000000000009';

    private const string ACTOR = '0194f3a0-0103-7000-8000-000000000003';

    private const string ROLE = '0194f3a0-0104-7000-8000-000000000004';

    private const string OPERATION = '0194f3a0-0105-7000-8000-000000000005';

    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    /** @var array<string, array{company: string, actions: list<string>, acl: int, state: string, title: string}> */
    private array $records = [];

    /** @var list<OperationContext> */
    private array $seenContexts = [];

    public function test_resolve_access_batch_and_summary_batch(): void
    {
        $items = [];
        $expectedVisible = [];
        for ($i = 0; $i < EntityAuthorityService::MAX_BATCH_ITEMS; ++$i) {
            $id = self::uuid(0x1000 + $i);
            $items[] = ['type' => 'sales.deal', 'id' => $id];
            if ($i % 2 === 0) {
                $this->records['sales.deal:'.$id] = ['company' => self::COMPANY, 'actions' => ['view', 'comment', 'link'], 'acl' => 7 + $i, 'state' => 'open', 'title' => 'Deal '.$i];
                $expectedVisible[$id] = 7 + $i;
            }
        }

        $ctx = $this->context(remainingMs: 2000, slots: ['plan:base']);
        $query = new ResolveAccessBatchQuery($this->authority());
        $output = $query->execute(new ResolveAccessBatchInput('discussion_bind', $items), $ctx);

        self::assertCount(100, $output->results);
        foreach ($output->toArray()['results'] as $index => $result) {
            self::assertSame($items[$index]['id'], $result['id'], 'Results keep the request order.');
            if (isset($expectedVisible[$result['id']])) {
                self::assertTrue($result['visible']);
                self::assertSame(['view', 'comment', 'link'], $result['allowed_actions']);
                self::assertSame($expectedVisible[$result['id']], $result['acl_version']);
                self::assertSame('open', $result['lifecycle_state']);
                self::assertSame('urn:flex:deal:'.$result['id'].':participants', $result['principal_group_urn']);
                continue;
            }
            self::assertSame(self::hiddenPayload('sales.deal', $result['id']), $result);
        }

        // Identity is taken from the signed OperationContext only.
        self::assertNotEmpty($this->seenContexts);
        foreach ($this->seenContexts as $seen) {
            self::assertSame(self::ACTOR, $seen->actorId->value);
            self::assertSame(self::ROLE, $seen->activeRoleId?->value);
            self::assertSame(['plan:base'], $seen->licensedAppSlots);
        }
        try {
            $rejected = $query->execute(new ResolveAccessBatchInput('discussion_bind', [
                ['type' => 'sales.deal', 'id' => self::uuid(0x1000), 'actor_user_id' => self::uuid(0x9999)],
            ]), $ctx);
            self::fail('Identity fields in the body must be rejected: '.count($rejected->results));
        } catch (DomainProblem $problem) {
            self::assertSame('entities.validation_failed', $problem->errorCode);
            self::assertSame(400, $problem->httpStatus());
        }

        // Summary batch: plan:base without the paid vertical slot -> RedactedEntityBadge, never 403.
        $dealId = self::uuid(0x1000);
        $objectId = self::uuid(0x2000);
        $this->records['vert_construction.object:'.$objectId] = [
            'company' => self::COMPANY, 'actions' => ['view'], 'acl' => 3, 'state' => 'active', 'title' => 'Secret estimate 1 250 000 RUB',
        ];
        // resolve_access_batch stays strictly fail-closed on unlicensed paid slots even with plan:base.
        $unlicensedAccess = $query->execute(
            new ResolveAccessBatchInput('discussion_bind', [['type' => 'vert_construction.object', 'id' => $objectId]]),
            $ctx,
        );
        self::assertSame(self::hiddenPayload('vert_construction.object', $objectId), $unlicensedAccess->results[0]->toArray());

        $summaryOutput = (new GetSummaryBatchQuery($this->authority()))->execute(new GetSummaryBatchInput([
            ['type' => 'sales.deal', 'id' => $dealId],
            ['type' => 'vert_construction.object', 'id' => $objectId],
            ['type' => 'sales.deal', 'id' => self::uuid(0x1001)],
        ]), $ctx);
        $projected = $summaryOutput->toArray()['results'];
        self::assertSame($projected, (new EntitySummaryProjector())->project($summaryOutput)['results']);

        self::assertSame(EntitySummaryProjector::KIND_SUMMARY, $projected[0]['kind']);
        self::assertSame('Deal 0', $projected[0]['summary']['title']);
        self::assertSame('stage: open', $projected[0]['summary']['subtitle']);

        self::assertSame(EntitySummaryProjector::KIND_REDACTED_BADGE, $projected[1]['kind']);
        self::assertTrue($projected[1]['visible']);
        self::assertSame(['title' => 'Construction object', 'acl_version' => 3, 'redacted' => true], $projected[1]['summary']);
        self::assertStringNotContainsString('RUB', json_encode($projected[1], JSON_THROW_ON_ERROR));

        self::assertSame(EntitySummaryProjector::KIND_HIDDEN, $projected[2]['kind']);
        self::assertNull($projected[2]['summary']);

        // With the slot licensed the full card is returned.
        $licensed = (new GetSummaryBatchQuery($this->authority()))->execute(
            new GetSummaryBatchInput([['type' => 'vert_construction.object', 'id' => $objectId]]),
            $this->context(remainingMs: 2000, slots: ['plan:base', 'app:construction']),
        );
        self::assertSame(EntitySummaryProjector::KIND_SUMMARY, (new EntitySummaryProjector())->project($licensed)['results'][0]['kind']);
    }

    public function test_hidden_and_not_found_are_byte_for_byte_identical(): void
    {
        $id = self::uuid(0x3000);
        $ctx = $this->context(remainingMs: 2000, slots: ['plan:base']);
        $query = new ResolveAccessBatchQuery($this->authority());
        $input = new ResolveAccessBatchInput('relation_link', [['type' => 'sales.deal', 'id' => $id]]);

        // 1. The UUID does not exist at all.
        $this->records = [];
        $absent = json_encode($query->execute($input, $ctx)->toArray(), JSON_THROW_ON_ERROR);

        // 2. The record exists but belongs to a foreign company (no access).
        $this->records['sales.deal:'.$id] = ['company' => self::FOREIGN_COMPANY, 'actions' => ['view'], 'acl' => 99, 'state' => 'won', 'title' => 'Foreign'];
        $foreign = json_encode($query->execute($input, $ctx)->toArray(), JSON_THROW_ON_ERROR);

        self::assertSame($absent, $foreign);
        self::assertSame(
            '{"results":[{"type":"sales.deal","id":"'.$id.'","visible":false,"allowed_actions":[],"acl_version":null,"lifecycle_state":null,"principal_group_urn":null}]}',
            $absent,
        );

        // 3. Unknown types and actors without an active role collapse to the very same shape.
        $unknown = (new ResolveAccessBatchQuery($this->authority()))->execute(
            new ResolveAccessBatchInput('relation_link', [['type' => 'unknown.thing', 'id' => $id]]),
            $ctx,
        )->results[0]->toArray();
        self::assertSame(self::hiddenPayload('unknown.thing', $id), $unknown);

        $this->records['sales.deal:'.$id]['company'] = self::COMPANY;
        $roleless = $query->execute($input, $this->context(remainingMs: 2000, slots: ['plan:base'], withRole: false));
        self::assertSame($absent, json_encode($roleless->toArray(), JSON_THROW_ON_ERROR));

        // 4. A misbehaving adapter that leaks fields on a hidden decision is normalized by the authority.
        $decision = EntityAuthorityService::decisionPayload(EntityAccessDecision::hidden(EntityTypeKey::fromString('sales.deal'), UuidV7::fromString($id)));
        self::assertSame(self::hiddenPayload('sales.deal', $id), $decision);
    }

    public function test_rejects_batch_over_100_and_insufficient_deadline_budget(): void
    {
        $query = new ResolveAccessBatchQuery($this->authority());
        $ctx = $this->context(remainingMs: 2000, slots: ['plan:base']);

        // 1. 101 items -> 400 entities.batch_limit_exceeded.
        $items = [];
        for ($i = 0; $i <= EntityAuthorityService::MAX_BATCH_ITEMS; ++$i) {
            $items[] = ['type' => 'sales.deal', 'id' => self::uuid(0x4000 + $i)];
        }
        try {
            $rejected = $query->execute(new ResolveAccessBatchInput('discussion_bind', $items), $ctx);
            self::fail('A batch of 101 items must be rejected: '.count($rejected->results));
        } catch (DomainProblem $problem) {
            self::assertSame('entities.batch_limit_exceeded', $problem->errorCode);
            self::assertSame(400, $problem->httpStatus());
        }

        // 2. Receiver: FlexCrm-Deadline-Remaining-Ms = 150 -> signed HMAC 504 entities.deadline_budget_exhausted.
        $tight = $this->context(remainingMs: 150, slots: ['plan:base']);
        $problem = null;
        try {
            $unused = $query->execute(new ResolveAccessBatchInput('discussion_bind', [['type' => 'sales.deal', 'id' => self::uuid(0x5000)]]), $tight);
            self::fail('Tight deadline must be rejected: '.count($unused->results));
        } catch (DomainProblem $caught) {
            $problem = $caught;
        }
        self::assertInstanceOf(DomainProblem::class, $problem);
        self::assertSame('entities.deadline_budget_exhausted', $problem->errorCode);
        self::assertSame(504, $problem->httpStatus());
        self::assertTrue($problem->isRetryable());
        self::assertSame([], $this->seenContexts, 'No adapter work happens below the receiver reserve.');

        $keys = new class implements KeyRingInterface {
            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey('k-'.$issuerCell, str_repeat('s', 40).$issuerCell);
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'k-'.$issuerCell ? $this->signingKey($issuerCell) : null;
            }
        };
        $receiver = new WireProtocol(new WireHeaderConfig('FlexCrm', 'crm', ['crm', 'messenger', 'central'], 'central'), $keys);
        $caller = new WireProtocol(new WireHeaderConfig('FlexCrm', 'messenger', ['crm', 'messenger', 'central'], 'central'), $keys);
        $request = new WireRequest('POST', '/internal/v1/entities/authority/resolve-access-batch', [
            'FlexCrm-Signature' => 'caller-signature',
            'FlexCrm-Operation-Id' => self::OPERATION,
            'FlexCrm-Deadline-Remaining-Ms' => '150',
            'Traceparent' => self::TRACEPARENT,
        ], '{"purpose":"discussion_bind","items":[]}');
        $signed = (new ProblemProjector(new ProblemProjectorConfig('urn:flexcrm:error:')))
            ->toSignedWireRejection($problem, $receiver, $request, '4bf92f3577b34da6a3ce929d0e0e4736');
        self::assertSame(504, $signed['status']);
        self::assertNotSame('', $signed['headers']['FlexCrm-Signature']);
        $envelope = json_decode($signed['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('entities_deadline_budget_exhausted', $envelope['problem']['error_code']);
        self::assertSame(504, $envelope['problem']['status']);
        self::assertSame($signed['headers']['FlexCrm-Signature'], $envelope['signature_hmac_sha256']);
        $receipt = $caller->verifyResponse($request, 'crm', new WireResponse($signed['status'], $signed['headers'], $signed['body']));
        self::assertSame(WireOutcome::NotApplied, $receipt->result->outcome, 'The caller authenticates the HMAC-signed 504.');

        // 3. Receiver admits exactly from 151 ms (no clamp, no hidden floor).
        $this->records['sales.deal:'.self::uuid(0x5001)] = ['company' => self::COMPANY, 'actions' => ['view'], 'acl' => 1, 'state' => 'open', 'title' => 'D'];
        $admitted = $query->execute(
            new ResolveAccessBatchInput('discussion_bind', [['type' => 'sales.deal', 'id' => self::uuid(0x5001)]]),
            $this->context(remainingMs: 151, slots: ['plan:base']),
        );
        self::assertTrue($admitted->results[0]->visible);

        // 4. Caller: a parent budget of 200 ms never dispatches the Wire RPC; 201 ms dispatches 151 ms unclamped.
        $sent = [];
        $send = static function (int $outboundMs) use (&$sent): string {
            $sent[] = $outboundMs;

            return 'sent';
        };
        try {
            EntityAuthorityService::dispatchWithinBudget(200, $send);
            self::fail('A 200 ms parent budget must not dispatch.');
        } catch (DomainProblem $tooTight) {
            self::assertSame('entities.deadline_budget_exhausted', $tooTight->errorCode);
            self::assertSame(504, $tooTight->httpStatus());
        }
        self::assertSame([], $sent);
        self::assertSame('sent', EntityAuthorityService::dispatchWithinBudget(201, $send));
        self::assertSame('sent', EntityAuthorityService::dispatchWithinBudget(30_000, $send));
        self::assertSame([151, 29_950], $sent, 'Outbound budget is parent - 50 ms, never narrowed to a fixed 30..150 ms window.');
    }

    private function authority(): EntityAuthorityService
    {
        $records = &$this->records;
        $seen = &$this->seenContexts;
        $adapter = new class($records, $seen) implements EntityAccessAdapter {
            /** @var array<string, array{company: string, actions: list<string>, acl: int, state: string, title: string}> */
            private array $records;

            /** @var list<OperationContext> */
            private array $seen;

            /**
             * @param array<string, array{company: string, actions: list<string>, acl: int, state: string, title: string}> $records
             * @param list<OperationContext> $seen
             */
            public function __construct(array &$records, array &$seen)
            {
                $this->records = &$records;
                $this->seen = &$seen;
            }

            public function supportedTypes(): array
            {
                return ['sales.*', 'vert_construction.*'];
            }

            public function resolveAccess(array $items, OperationContext $ctx): array
            {
                $this->seen[] = $ctx;
                $out = [];
                foreach ($items as $item) {
                    $ref = new EntityRef($item->type, $item->id);
                    $record = $this->records[$item->type->value.':'.$item->id->value] ?? null;
                    if ($record === null || $record['company'] !== $ctx->activeScopeId?->value) {
                        // Deliberately inconsistent: hidden decisions come back in different ways.
                        if ($record !== null) {
                            $out[$ref->toUrn()] = EntityAccessDecision::hidden($item->type, $item->id);
                        }
                        continue;
                    }
                    $out[$ref->toUrn()] = new EntityAccessDecision(
                        type: $item->type,
                        id: $item->id,
                        visible: true,
                        allowedActions: $record['actions'],
                        aclVersion: $record['acl'],
                        lifecycleState: $record['state'],
                        principalGroupUrn: 'urn:flex:'.$item->type->entity().':'.$item->id->value.':participants',
                    );
                }

                return $out;
            }

            public function exists(array $refs, OperationContext $ctx): array
            {
                $out = [];
                foreach ($refs as $ref) {
                    $out[$ref->toUrn()] = isset($this->records[$ref->type->value.':'.$ref->id->value]);
                }

                return $out;
            }

            public function summaries(array $refs, OperationContext $ctx): array
            {
                $out = [];
                foreach ($refs as $ref) {
                    $record = $this->records[$ref->type->value.':'.$ref->id->value] ?? null;
                    if ($record !== null) {
                        $out[$ref->toUrn()] = new EntitySummaryItem($ref, $record['title'], 'stage: '.$record['state'], 'badge_'.$record['state'], '2026-12-03T10:00:00Z', $record['acl']);
                    }
                }

                return $out;
            }
        };

        $contributor = new class implements EntityTypeContributor {
            public function entityTypes(): array
            {
                $profiles = ['discussionProfile' => new DiscussionProfile(true), 'driveProfile' => new DriveProfile(true)];

                return [
                    new EntityTypeDescriptor(EntityTypeKey::fromString('sales.deal'), 'crm', 'sales.deals', 'Deal', new RetentionProfile(defaultLegalBasis: '152fz_art21'), extensions: $profiles),
                    new EntityTypeDescriptor(
                        EntityTypeKey::fromString('vert_construction.object'),
                        'crm',
                        'vert_construction.objects',
                        'Construction object',
                        new RetentionProfile(defaultLegalBasis: '152fz_art21'),
                        requiredAppSlot: 'app:construction',
                        extensions: $profiles,
                    ),
                ];
            }
        };
        $catalog = new class implements EntityTypeCatalogRepository {
            public function listActive(?string $companyId): array
            {
                return [];
            }

            public function find(string $typeKey): ?array
            {
                return null;
            }

            public function findActiveForCompany(array $typeKeys, ?string $companyId): array
            {
                return [];
            }

            public function insert(array $record): array
            {
                return ['record' => $record, 'created' => true];
            }
        };

        $registry = new EntityTypeRegistry([$contributor], $catalog, [$adapter]);

        return new EntityAuthorityService($registry, null, static fn (): int => self::NOW_NS);
    }

    /**
     * @param list<string> $slots
     */
    private function context(int $remainingMs, array $slots, bool $withRole = true): OperationContext
    {
        return new OperationContext(
            appId: 'crm',
            accountId: UuidV7::fromString(self::ACCOUNT),
            activeScopeId: UuidV7::fromString(self::COMPANY),
            scopeMode: 'scoped',
            visibleScopeIds: [self::COMPANY],
            actorId: UuidV7::fromString(self::ACTOR),
            activeRoleId: $withRole ? UuidV7::fromString(self::ROLE) : null,
            scopePath: null,
            licensedAppSlots: $slots,
            policyEpoch: 1,
            operationId: UuidV7::fromString(self::OPERATION),
            idempotencyKey: null,
            traceparent: self::TRACEPARENT,
            deadline: self::NOW_NS + $remainingMs * 1_000_000,
            channel: 'wire',
            callerApp: 'messenger',
        );
    }

    /**
     * @return array{type: string, id: string, visible: false, allowed_actions: array{}, acl_version: null, lifecycle_state: null, principal_group_urn: null}
     */
    private static function hiddenPayload(string $type, string $id): array
    {
        return [
            'type' => $type,
            'id' => $id,
            'visible' => false,
            'allowed_actions' => [],
            'acl_version' => null,
            'lifecycle_state' => null,
            'principal_group_urn' => null,
        ];
    }

    private static function uuid(int $suffix): string
    {
        return sprintf('0194f3a0-0200-7000-8000-%012x', $suffix);
    }
}
