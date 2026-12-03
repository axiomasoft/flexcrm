<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Jobs;

use Closure;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\{WireOperation, WireOutcome};
use Illuminate\Database\DatabaseManager;
use LogicException;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * Cursor-paginated announcement fanout job reading feed_announcement_targets in chunks <= 50
 * and dispatching them outside DB transactions over signed Wire RPC to Messenger/Notifications.
 */
final readonly class FeedAnnouncementFanoutJob
{
    public const string PATH = '/internal/v1/notifications/dispatch-batch';
    public const string OPERATION = 'messenger.notifications.dispatch_batch';
    public const int MAX_BATCH_SIZE = 50;

    /** @param Closure(ScopeContext, string): WireContext $wireIdentity */
    public function __construct(
        private DatabaseManager $database,
        private TariffGatePort $tariffs,
        private ConnectionHygiene $hygiene,
        private WireClient $wire,
        private Closure $wireIdentity,
    ) {}

    public function handle(ScopeContext $scope, string $postId, string $sourceEventId): int
    {
        $limit = min(self::MAX_BATCH_SIZE, (int) ($this->tariffs->limitFor($scope->accountId, 'soc.fanout_batch_size') ?? (string) self::MAX_BATCH_SIZE));
        if ($limit < 1) {
            throw new LogicException('Feed fanout is disabled by the signed tariff.');
        }

        $company = (string) $scope->scopeId;
        $db = $this->database->connection('pgsql');
        $cursor = null;
        $chunkIndex = 0;
        $totalAccepted = 0;

        do {
            $users = TenantSqlTransaction::readOnly($db, $scope, static function () use ($db, $company, $postId, $cursor, $limit): array {
                $rows = $cursor === null
                    ? $db->select(
                        "SELECT user_id FROM feed.feed_announcement_targets
                         WHERE company_id = ? AND post_id = ? AND status = 'pending' ORDER BY user_id LIMIT ?",
                        [$company, $postId, $limit],
                        false,
                    )
                    : $db->select(
                        "SELECT user_id FROM feed.feed_announcement_targets
                         WHERE company_id = ? AND post_id = ? AND status = 'pending' AND user_id > ? ORDER BY user_id LIMIT ?",
                        [$company, $postId, $cursor, $limit],
                        false,
                    );

                return array_map(static fn (object $row): string => (string) $row->user_id, $rows);
            });

            if ($users === []) {
                break;
            }

            $this->hygiene->assertIdle();
            $items = array_map(static fn (string $userId): array => [
                'source_event_id' => $sourceEventId,
                'recipient_id' => $userId,
                'category' => 'requires_ack',
                'is_mandatory_immediate' => true,
                'payload' => ['post_id' => $postId],
            ], $users);

            $idempotencyKey = "fanout:{$sourceEventId}:{$chunkIndex}";
            $operationId = Uuid::uuid7()->toString();
            $identity = ($this->wireIdentity)($scope, 'messenger');
            $receipt = $this->wire->call(
                new WireOperation(self::OPERATION, 'POST', self::PATH),
                $identity,
                $operationId,
                $idempotencyKey,
                json_encode(['items' => $items], JSON_THROW_ON_ERROR),
            );

            if ($receipt->result->outcome !== WireOutcome::Applied || $receipt->result->status !== 200) {
                throw new RuntimeException('Announcement notification batch dispatch failed.');
            }

            $totalAccepted += (int) ($receipt->result->data->accepted ?? count($items));
            $cursor = count($users) === $limit ? end($users) : null;
            ++$chunkIndex;
        } while ($cursor !== null);

        return $totalAccepted;
    }
}
