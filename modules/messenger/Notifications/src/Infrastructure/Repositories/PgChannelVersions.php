<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use FlexCrm\Modules\Notifications\Application\Ports\ChannelVersions;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class PgChannelVersions implements ChannelVersions
{
    public function __construct(private DatabaseManager $database) {}

    public function current(string $space, string $channel, bool $lock = false): ?int
    {
        $db = $this->database->connection('pgsql');
        if ($db->transactionLevel() !== 1) {
            throw new LogicException('Channel versions require a bound tenant transaction.');
        }
        if ($db->getConfig('username') === 'messenger_worker' && $space === 'msg') {
            $row = $db->selectOne(<<<'SQL'
                SELECT messenger.read_realtime_channel_version_v1(?, ?::uuid,
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id',true),'')::uuid,
                    b.incarnation, b.recovery_generation, ?::boolean) AS acl_version
                  FROM public.tenant_binding b WHERE b.singleton
                SQL, [$space, $channel, $lock], false);
            return $row?->acl_version === null ? null : (int) $row->acl_version;
        }
        $sql = match ($space) {
            'ent' => "SELECT acl_version FROM messenger.msg_entity_channels WHERE chatom_channel_id = ? AND status = 'active'",
            'msg' => 'SELECT acl_version FROM messenger.msg_channel_scopes WHERE chatom_channel_id = ?',
            'omni' => 'SELECT acl_version FROM messenger.msg_omnichannel_bindings WHERE chatom_channel_id = ?',
        };
        if ($lock) {
            $sql .= ' FOR SHARE';
        }
        $row = $db->selectOne($sql, [$channel], false);

        return $row === null ? null : (int) $row->acl_version;
    }
}
