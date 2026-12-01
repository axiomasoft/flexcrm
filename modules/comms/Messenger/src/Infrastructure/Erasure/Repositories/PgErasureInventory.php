<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Erasure\Repositories;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Messenger\Application\Erasure\Services\SubjectErasureOrchestrator;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final readonly class PgErasureInventory
{
    private const array REQUIRED_RELATIONS = [
        'social.sck_posts', 'social.sck_post_revisions', 'social.feed_stream_entries', 'social.feed_post_mentions',
        'comms.msg_channel_scopes', 'comms.msg_entity_subscriptions', 'comms.msg_member_watermarks',
        'comms.msg_thread_subscriptions', 'comms.msg_search_index', 'audit.sys_audit_log', 'audit.sys_erasure_certificates',
    ];

    public function __construct(private ConnectionInterface $db) {}

    /** @return list<string> */
    public function verify(ScopeContext $scope): array
    {
        return TenantSqlTransaction::readOnly($this->db, $scope, function (): array {
            $spaces = SubjectErasureOrchestrator::REQUIRED_SPACES;
            $relations = array_merge(array_map(static fn (string $space): string => 'comms.'.$space, $spaces),
                self::REQUIRED_RELATIONS);
            foreach ($relations as $relation) {
                if ($this->db->scalar("SELECT COALESCE(has_table_privilege(to_regclass(?), 'SELECT'), false)",
                    [$relation], false) !== true) {
                    throw new RuntimeException('An erasure relation is unavailable.');
                }
            }

            $spaceNames = ['entity_discussions', 'default', 'omnichannel'];
            foreach ($spaces as $index => $relation) {
                if ($this->db->table('comms.'.$relation)->where('space', $spaceNames[$index])
                    ->where('id_strategy', 'uuid7')->count() !== 1) {
                    throw new RuntimeException('An erasure space is missing its expected schema state.');
                }
            }

            return $spaces;
        });
    }
}
