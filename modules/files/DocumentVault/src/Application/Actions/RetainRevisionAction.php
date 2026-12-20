<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Server\WireReplayRace;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireResult;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadDrivePageRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadNodeInspectorRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use Illuminate\Database\Connection;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Enums\ScanStatus;

final readonly class RetainRevisionAction
{
    public function __construct(
        private ReadDrivePageRepository $pages,
        private ReadNodeInspectorRepository $inspector,
        private ReadProjectWriteScopeClient $projects,
        private SelectRevisionAction $revisions,
        private VaulterDatabase $vault,
        private DocumentsManager $documents,
    ) {}

    /** Enter at Tx0. Project admission may perform I/O before it opens the publishing transaction. */
    #[\NoDiscard]
    public function execute(FilesDrivePrincipal $actor, SelectRevisionInput $input, WireCall $call): WireResult
    {
        $drive = $this->pages->driveOf($actor, $input->node);

        return $this->projects->room($actor->scope, $drive, $input->node, function (Connection $db) use ($actor, $input, $call, $drive): WireResult {
            if ($db !== $this->vault->connection() || $db->getConfig('username') !== 'office_files_runtime') {
                throw new WireError('retention_unavailable', 503, 'The Files owner transaction is unavailable.', true);
            }
            $db->statement("SET LOCAL lock_timeout = '1ms'");
            $db->scalar("SELECT pg_catalog.set_config('statement_timeout', ?, true)", [(string) $call->deadline->statementTimeoutMs()], false);
            $store = new WireCommandStore('files', 'files_wire_commands', false);
            $store->tryLock($db, $call);
            $replay = $store->observeReplay($db, $call);

            // Match Vaulter's tree → node → file/document → revision order before checking the scan.
            if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock_shared(pg_catalog.hashtextextended(?, 0))',
                ['vaulter:drives:'.$drive], false) !== true) {
                throw new WireError('drive_busy', 409, 'The drive is busy.', true);
            }
            $revision = $this->revisions->inspect($db, $actor, $drive, $input, retain: true);
            if ($replay !== null) {
                self::confirmReplay($replay, $input, $call->operationId, $revision['retained']);
                $actor->assertCurrent($db);
                $call->deadline->statementTimeoutMs();

                return $replay;
            }

            $handle = $this->inspector->handle($db, $actor, $drive)->withCorrelationId($call->operationId);
            if ($revision['kind'] === 'file') {
                $saved = $handle->files()->setRevisionRetention($input->node, $revision['id'], keepForever: true);
                $matches = $saved->fileNodeId === $input->node && $saved->scanStatus === ScanStatus::Clean;
            } else {
                $saved = $this->documents->in($handle)->setRetention($input->node, $revision['id'], keepForever: true);
                $matches = $saved->nodeId === $input->node;
            }
            if (!$matches || !$saved->keepForever || $saved->id !== $revision['id']) {
                throw new WireError('retention_mismatch', 409, 'The exact revision was not retained.');
            }

            $actor->assertCurrent($db);
            $result = WireResult::applied((object) [
                'nodeId' => $input->node, 'revisionId' => $saved->id, 'operationId' => $call->operationId,
                'retention' => 'keep_forever', 'receiptRef' => UuidV7::generate(),
            ]);
            try {
                $store->remember($db, $call, $result);
            } catch (WireReplayRace) {
                // Roll back our write. A retry must recheck the winner's receipt under the same locks.
                throw new WireError('retention_busy', 409, 'Retry the original retention command.', true);
            }
            $call->deadline->statementTimeoutMs();

            return $result;
        });
    }

    public static function confirmReplay(WireResult $result, SelectRevisionInput $input, string $operation, bool $retained): void
    {
        $data = $result->data;
        if ($data === null || !$retained || !$result->replayed || $result->status !== 200 || count((array) $data) !== 5
            || ($data->nodeId ?? null) !== $input->node || ($data->revisionId ?? null) !== $input->revisionId
            || ($data->operationId ?? null) !== $operation || ($data->retention ?? null) !== 'keep_forever'
            || !is_string($data->receiptRef ?? null) || !UuidV7::isValid($data->receiptRef)) {
            throw new WireError('retention_mismatch', 409, 'Stored retention could not be confirmed.');
        }
    }
}
