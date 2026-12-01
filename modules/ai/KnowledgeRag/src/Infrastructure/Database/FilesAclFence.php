<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure\Database;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use Illuminate\Database\DatabaseManager;

final readonly class FilesAclFence
{
    public function __construct(private DatabaseManager $connections, private ConnectionHygiene $hygiene) {}

    public function reached(McpCallContext $context, mixed $lsn): bool
    {
        $remaining = $context->deadline->remainingMs();
        if ($remaining < 1 || !is_string($lsn) || !preg_match('~\A[0-9A-Fa-f]{1,8}/[0-9A-Fa-f]{1,8}\z~', $lsn)) {
            return false;
        }
        $this->hygiene->assertIdle();
        $timeout = min(120, $remaining);
        // Files and AI share the bound tenant primary. Fence before opening a fresh snapshot.
        $db = $this->connections->connection('pgsql');
        $row = $db->selectOne("WAIT FOR LSN '{$lsn}' WITH (MODE 'primary_flush', TIMEOUT '{$timeout}ms', NO_THROW)", [], false);

        return is_string($row->status ?? null) && strtolower($row->status) === 'success';
    }
}
