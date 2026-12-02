<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Unit;

use FlexChassis\Runtime\Operations\{ManifestCompiler, ManifestCompilerConfig};
use FlexCrm\Modules\Audit\AuditModuleManifest;
use FlexCrm\Modules\Feed\FeedModuleManifest;
use FlexCrm\Modules\Messenger\MessengerModuleManifest;
use FlexCrm\Modules\Notifications\NotificationsModuleManifest;
use FlexCrm\Sdk\Attributes\{ExposeMcp, Operation};
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class FeedSdkOperationsAndMcpNamesTest extends TestCase
{
    public function testAllFourModuleManifestsCompileCleanlyWithCanonicalMcpNamesAndNoSchemaCollisions(): void
    {
        $bridge = new SdkManifestBridge();
        $compiler = new ManifestCompiler();

        $messengerSpecs = $bridge->bridgeManifests([
            new MessengerModuleManifest(),
            new NotificationsModuleManifest(),
        ], 'messenger');
        $messengerCompiled = $compiler->compile(
            $messengerSpecs,
            new ManifestCompilerConfig('messenger', 'FlexCrm-', '2026-03-26'),
        );

        $feedSpecs = $bridge->bridgeManifests([
            new FeedModuleManifest(),
            new AuditModuleManifest(),
        ], 'feed');
        $feedCompiled = $compiler->compile(
            $feedSpecs,
            new ManifestCompilerConfig('feed', 'FlexCrm-', '2026-03-26'),
        );

        self::assertSame(24, $messengerCompiled->operationsCount);
        self::assertSame(21, $feedCompiled->operationsCount);

        $messengerMcp = json_decode($messengerCompiled->mcpToolsJson, true, flags: JSON_THROW_ON_ERROR);
        $feedMcp = json_decode($feedCompiled->mcpToolsJson, true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(19, $messengerMcp['tools'] ?? []);
        self::assertCount(16, $feedMcp['tools'] ?? []);

        $messengerNames = array_column($messengerMcp['tools'] ?? [], 'name');
        sort($messengerNames);
        self::assertSame([
            'messenger_channel_list',
            'messenger_discussion_bind_attachment',
            'messenger_discussion_ensure_or_get',
            'messenger_discussion_get_thread_replies',
            'messenger_discussion_list_messages',
            'messenger_discussion_mark_read',
            'messenger_discussion_post_internal_message',
            'messenger_discussion_post_whisper_note',
            'messenger_discussion_search_messages',
            'messenger_discussion_toggle_reaction',
            'messenger_omnichannel_list_channels',
            'messenger_omnichannel_send_external_reply',
            'messenger_poll_create',
            'messenger_space_get_unread_summary',
            'notifications_inbox_list',
            'notifications_inbox_mark_read',
            'notifications_preferences_update_quiet_hours',
            'notifications_subscriptions_get_entity_state',
            'notifications_subscriptions_update_entity_mute',
        ], $messengerNames);

        $feedNames = array_column($feedMcp['tools'] ?? [], 'name');
        sort($feedNames);
        self::assertSame([
            'audit_compliance_bundle_export',
            'audit_events_query',
            'audit_merkle_proof_verify',
            'feed_ack_report_get',
            'feed_announcement_acknowledge',
            'feed_announcement_publish',
            'feed_group_create',
            'feed_group_manage_member',
            'feed_groups_list',
            'feed_poll_create',
            'feed_poll_results_get',
            'feed_poll_vote',
            'feed_post_create',
            'feed_post_get',
            'feed_posts_list',
            'feed_posts_search',
        ], $feedNames);

        foreach ([
            MessengerModuleManifest::class,
            NotificationsModuleManifest::class,
            FeedModuleManifest::class,
            AuditModuleManifest::class,
        ] as $manifestClass) {
            $manifest = new $manifestClass();
            foreach ($manifest->operationClasses() as $opClass) {
                $ref = new ReflectionClass($opClass);
                self::assertCount(1, $ref->getAttributes(Operation::class));
                self::assertNotEmpty($ref->getMethod('execute')->getAttributes(\NoDiscard::class));
                foreach ($ref->getAttributes(ExposeMcp::class) as $mcpAttr) {
                    /** @var ExposeMcp $mcp */
                    $mcp = $mcpAttr->newInstance();
                    self::assertDoesNotMatchRegularExpression('/\./', $mcp->name);
                    self::assertMatchesRegularExpression(ExposeMcp::NAME_PATTERN, $mcp->name);
                }
            }
        }
    }
}
