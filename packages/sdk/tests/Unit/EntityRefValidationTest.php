<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Tests\Unit;

use Closure;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use FlexCrm\Sdk\Entity\EntityAccessDecision;
use FlexCrm\Sdk\Entity\EntityAccessRequestItem;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Entity\EntitySummaryItem;
use FlexCrm\Sdk\Entity\EntityTypeDescriptor;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Entity\RetentionProfile;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntityRefValidationTest extends TestCase
{
    private const string DEAL_ID = '0190f1b2-3c4d-7e5f-8a6b-1c2d3e4f5a6b';

    private const string OTHER_ID = '0190f1b2-3c4d-7e5f-9a6b-1c2d3e4f5a6c';

    public function test_entity_type_key_parses_domain_and_entity(): void
    {
        $key = EntityTypeKey::fromString('sales.deal');

        self::assertSame('sales.deal', $key->value);
        self::assertSame('sales.deal', $key->toString());
        self::assertSame('sales', $key->domain());
        self::assertSame('deal', $key->entity());
        self::assertFalse($key->isSmartProcess());
        self::assertTrue($key->equals(EntityTypeKey::fromString('sales.deal')));
        self::assertFalse($key->equals(EntityTypeKey::fromString('sales.lead')));
    }

    public function test_smart_process_and_vertical_keys_are_accepted(): void
    {
        $smartProcess = EntityTypeKey::fromString('sp.equipment_rental');
        self::assertTrue($smartProcess->isSmartProcess());
        self::assertSame('sp', $smartProcess->domain());
        self::assertSame('equipment_rental', $smartProcess->entity());

        $vertical = EntityTypeKey::fromString('vert_construction.ks2_act');
        self::assertFalse($vertical->isSmartProcess());
        self::assertSame('vert_construction', $vertical->domain());

        self::assertFalse(EntityTypeKey::fromString('spx.tender')->isSmartProcess());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidEntityTypeKeys(): iterable
    {
        yield 'uppercase' => ['Sales.Deal'];
        yield 'missing domain' => ['deal'];
        yield 'three segments' => ['a.b.c'];
        yield 'three long segments' => ['sales.deal.extra'];
        yield 'empty' => [''];
        yield 'single char domain' => ['s.deal'];
        yield 'leading digit' => ['1sales.deal'];
        yield 'hyphen' => ['sales.deal-item'];
        yield 'domain too long' => [str_repeat('a', 33).'.deal'];
        yield 'entity too long' => ['sales.'.str_repeat('d', 49)];
        yield 'trailing newline' => ["sales.deal\n"];
    }

    #[DataProvider('invalidEntityTypeKeys')]
    public function test_entity_type_key_rejects_malformed_value(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        $_ = EntityTypeKey::fromString($value);
    }

    public function test_entity_ref_builds_canonical_urn(): void
    {
        $ref = EntityRef::of('sales.deal', self::DEAL_ID);

        self::assertSame('urn:flex:entity:sales.deal:'.self::DEAL_ID, $ref->toUrn());
        self::assertSame('sales.deal', $ref->type->value);
        self::assertSame(self::DEAL_ID, $ref->id->value);
        self::assertTrue($ref->equals(new EntityRef(EntityTypeKey::fromString('sales.deal'), UuidV7::fromString(self::DEAL_ID))));
        self::assertFalse($ref->equals(EntityRef::of('sales.deal', self::OTHER_ID)));
        self::assertFalse($ref->equals(EntityRef::of('sales.lead', self::DEAL_ID)));
    }

    public function test_entity_ref_rejects_malformed_parts(): void
    {
        $this->assertThrows(static fn (): EntityRef => EntityRef::of('Sales.Deal', self::DEAL_ID));
        $this->assertThrows(static fn (): EntityRef => EntityRef::of('sales.deal', 'not-a-uuid'));
        $this->assertThrows(static fn (): EntityRef => EntityRef::of('sales.deal', '0190f1b2-3c4d-4e5f-8a6b-1c2d3e4f5a6b'));
    }

    public function test_hidden_decision_is_indistinguishable_from_not_found(): void
    {
        $decision = EntityAccessDecision::hidden(EntityTypeKey::fromString('sales.deal'), UuidV7::fromString(self::DEAL_ID));

        self::assertFalse($decision->visible);
        self::assertSame([], $decision->allowedActions);
        self::assertNull($decision->aclVersion);
        self::assertNull($decision->lifecycleState);
        self::assertNull($decision->principalGroupUrn);
        self::assertFalse($decision->allows('view'));
    }

    public function test_visible_decision_carries_actions_and_principal_group(): void
    {
        $decision = new EntityAccessDecision(
            type: EntityTypeKey::fromString('sales.deal'),
            id: UuidV7::fromString(self::DEAL_ID),
            visible: true,
            allowedActions: ['view', 'comment', 'attach_file'],
            aclVersion: 14,
            lifecycleState: 'open',
            principalGroupUrn: 'urn:flex:deal:'.self::DEAL_ID.':participants',
        );

        self::assertTrue($decision->visible);
        self::assertTrue($decision->allows('attach_file'));
        self::assertFalse($decision->allows('delete'));
        self::assertSame(14, $decision->aclVersion);
        self::assertSame('urn:flex:deal:'.self::DEAL_ID.':participants', $decision->principalGroupUrn);

        $projectGroup = new EntityAccessDecision(
            type: EntityTypeKey::fromString('tasks.project'),
            id: UuidV7::fromString(self::OTHER_ID),
            visible: true,
            allowedActions: [],
            aclVersion: 0,
            lifecycleState: null,
            principalGroupUrn: 'urn:flex:project:'.self::OTHER_ID.':*',
        );
        self::assertSame([], $projectGroup->allowedActions);
    }

    /**
     * @return iterable<string, array{Closure(EntityTypeKey, UuidV7): EntityAccessDecision}>
     */
    public static function antiOracleBreaches(): iterable
    {
        yield 'hidden with allowed actions' => [
            static fn (EntityTypeKey $type, UuidV7 $id): EntityAccessDecision => new EntityAccessDecision($type, $id, visible: false, allowedActions: ['view'], aclVersion: 1, lifecycleState: null, principalGroupUrn: null),
        ];
        yield 'hidden with lifecycle state' => [
            static fn (EntityTypeKey $type, UuidV7 $id): EntityAccessDecision => new EntityAccessDecision($type, $id, visible: false, allowedActions: [], aclVersion: null, lifecycleState: 'archived', principalGroupUrn: null),
        ];
        yield 'hidden with principal group urn' => [
            static fn (EntityTypeKey $type, UuidV7 $id): EntityAccessDecision => new EntityAccessDecision($type, $id, visible: false, allowedActions: [], aclVersion: null, lifecycleState: null, principalGroupUrn: 'urn:flex:deal:x:participants'),
        ];
        yield 'hidden with acl version' => [
            static fn (EntityTypeKey $type, UuidV7 $id): EntityAccessDecision => new EntityAccessDecision($type, $id, visible: false, allowedActions: [], aclVersion: 7, lifecycleState: null, principalGroupUrn: null),
        ];
    }

    /**
     * @param Closure(EntityTypeKey, UuidV7): EntityAccessDecision $factory
     */
    #[DataProvider('antiOracleBreaches')]
    public function test_hidden_decision_rejects_anti_oracle_breach(Closure $factory): void
    {
        $this->expectException(InvalidArgumentException::class);

        $_ = $factory(EntityTypeKey::fromString('sales.deal'), UuidV7::fromString(self::DEAL_ID));
    }

    public function test_visible_decision_rejects_malformed_fields(): void
    {
        $type = EntityTypeKey::fromString('sales.deal');
        $id = UuidV7::fromString(self::DEAL_ID);

        $this->assertThrows(static fn (): EntityAccessDecision => new EntityAccessDecision($type, $id, true, ['view', 'view'], 1, null, null));
        $this->assertThrows(static fn (): EntityAccessDecision => new EntityAccessDecision($type, $id, true, ['View'], 1, null, null));
        $this->assertThrows(static fn (): EntityAccessDecision => new EntityAccessDecision($type, $id, true, [1 => 'view'], 1, null, null)); // @phpstan-ignore argument.type
        $this->assertThrows(static fn (): EntityAccessDecision => new EntityAccessDecision($type, $id, true, ['view'], -1, null, null));
        $this->assertThrows(static fn (): EntityAccessDecision => new EntityAccessDecision($type, $id, true, ['view'], 1, 'Open State', null));
        $this->assertThrows(static fn (): EntityAccessDecision => new EntityAccessDecision($type, $id, true, ['view'], 1, null, 'group:participants'));
    }

    public function test_access_request_item_fences_acl_version(): void
    {
        $type = EntityTypeKey::fromString('sales.deal');
        $id = UuidV7::fromString(self::DEAL_ID);

        self::assertNull((new EntityAccessRequestItem($type, $id))->minAclVersion);
        self::assertSame(0, (new EntityAccessRequestItem($type, $id, 0))->minAclVersion);
        $this->assertThrows(static fn (): EntityAccessRequestItem => new EntityAccessRequestItem($type, $id, -1));
    }

    public function test_summary_item_supports_redacted_badge(): void
    {
        $ref = EntityRef::of('vert_construction.ks2_act', self::DEAL_ID);

        $redacted = new EntitySummaryItem(
            ref: $ref,
            title: 'Restricted record',
            subtitle: null,
            statusBadge: null,
            updatedAtIso: '2026-12-02T09:17:18Z',
            aclVersion: 3,
            redactedBadge: true,
        );
        self::assertTrue($redacted->redactedBadge);
        self::assertNull($redacted->subtitle);

        $full = new EntitySummaryItem($ref, 'KS-2 #42', 'Object Alpha', 'signed', '2026-12-02T13:17:18.123456+04:00', 3);
        self::assertFalse($full->redactedBadge);
        self::assertSame('signed', $full->statusBadge);

        $nanos = new EntitySummaryItem($ref, 'KS-2 #43', null, null, '2026-12-02T13:17:18.123456789+04:00', 4);
        self::assertSame('2026-12-02T13:17:18.123456789+04:00', $nanos->updatedAtIso);
    }

    public function test_summary_item_rejects_malformed_or_leaking_values(): void
    {
        $ref = EntityRef::of('sales.deal', self::DEAL_ID);

        $this->assertThrows(static fn (): EntitySummaryItem => new EntitySummaryItem($ref, ' ', null, null, '2026-12-02T09:17:18Z', 1));
        $this->assertThrows(static fn (): EntitySummaryItem => new EntitySummaryItem($ref, 'Deal', null, null, '2026-12-02 09:17:18', 1));
        $this->assertThrows(static fn (): EntitySummaryItem => new EntitySummaryItem($ref, 'Deal', null, null, '2026-12-02T09:17:18.Z', 1));
        $this->assertThrows(static fn (): EntitySummaryItem => new EntitySummaryItem($ref, 'Deal', null, null, '2026-02-30T09:17:18Z', 1));
        $this->assertThrows(static fn (): EntitySummaryItem => new EntitySummaryItem($ref, 'Deal', null, null, '2026-12-02T09:17:18Z', -1));
        $this->assertThrows(static fn (): EntitySummaryItem => new EntitySummaryItem($ref, 'Deal', 'Secret margin', null, '2026-12-02T09:17:18Z', 1, true));
        $this->assertThrows(static fn (): EntitySummaryItem => new EntitySummaryItem($ref, 'Deal', null, 'won', '2026-12-02T09:17:18Z', 1, true));
    }

    public function test_entity_type_descriptor_and_profiles(): void
    {
        $descriptor = new EntityTypeDescriptor(
            typeKey: EntityTypeKey::fromString('vert_construction.ks2_act'),
            ownerCell: 'crm',
            qualifiedTable: 'vert_construction.ks2_acts',
            displayName: 'KS-2 act',
            discussionProfile: new DiscussionProfile(enabled: true),
            driveProfile: new DriveProfile(enabled: true, defaultSubfolders: ['Acts', 'Photos'], usesPrincipalGroupUrn: true),
            retentionProfile: new RetentionProfile(supportsLegalHold402Fz: true, minRetentionDays: 1825),
            supportsBoards: true,
            requiredAppSlot: 'app:construction',
        );

        self::assertSame('crm', $descriptor->ownerCell);
        self::assertFalse($descriptor->discussionProfile->autoCreateChannel);
        self::assertTrue($descriptor->discussionProfile->supportsInternalWhisper);
        self::assertTrue($descriptor->discussionProfile->readOnlyOnMerge);
        self::assertSame('entity_drive', $descriptor->driveProfile->profileCode);
        self::assertSame('152fz_art21', $descriptor->retentionProfile->defaultLegalBasis);
        self::assertSame('app:construction', $descriptor->requiredAppSlot);
    }

    public function test_entity_type_descriptor_and_profiles_reject_invalid_values(): void
    {
        $build = static fn (string $cell, string $table, string $name, ?string $slot): EntityTypeDescriptor => new EntityTypeDescriptor(
            EntityTypeKey::fromString('sales.deal'),
            $cell,
            $table,
            $name,
            new DiscussionProfile(enabled: false),
            new DriveProfile(enabled: false),
            new RetentionProfile(),
            requiredAppSlot: $slot,
        );

        self::assertInstanceOf(EntityTypeDescriptor::class, $build('crm', 'sales.deals', 'Deal', 'plan:base'));
        $this->assertThrows(static fn (): EntityTypeDescriptor => $build('billing', 'sales.deals', 'Deal', null));
        $this->assertThrows(static fn (): EntityTypeDescriptor => $build('crm', 'deals', 'Deal', null));
        $this->assertThrows(static fn (): EntityTypeDescriptor => $build('crm', 'Sales.Deals', 'Deal', null));
        $this->assertThrows(static fn (): EntityTypeDescriptor => $build('crm', 'sales.deals', '', null));
        $this->assertThrows(static fn (): EntityTypeDescriptor => $build('crm', 'sales.deals', 'Deal', 'construction'));
        $this->assertThrows(static fn (): EntityTypeDescriptor => $build('crm', 'sales.deals', 'Deal', 'app:construction:external_seat'));

        $this->assertThrows(static fn (): DriveProfile => new DriveProfile(true, 'Bad Code'));
        $this->assertThrows(static fn (): DriveProfile => new DriveProfile(true, defaultSubfolders: ['Acts', 'Acts']));
        $this->assertThrows(static fn (): DriveProfile => new DriveProfile(true, defaultSubfolders: ['a/b']));
        $this->assertThrows(static fn (): DriveProfile => new DriveProfile(true, defaultSubfolders: ['..']));
        $this->assertThrows(static fn (): RetentionProfile => new RetentionProfile(minRetentionDays: -1));
        $this->assertThrows(static fn (): RetentionProfile => new RetentionProfile(defaultLegalBasis: 'Art 21'));
    }

    /**
     * @param Closure(): mixed $factory
     */
    private function assertThrows(Closure $factory): void
    {
        try {
            $factory();
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);

            return;
        }

        self::fail('Expected InvalidArgumentException was not thrown.');
    }
}
