<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Repositories;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\Collab\Application\Dtos\ReadRevisionStateInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadDrivePageRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadNodeInspectorRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Sheets\Types\SpreadsheetDocumentType;

final readonly class ReadRevisionStateRepository
{
    public function __construct(
        private ReadDrivePageRepository $pages,
        private ReadNodeInspectorRepository $inspector,
    ) {}

    public function read(FilesDrivePrincipal $actor, ReadRevisionStateInput $input, Request $request): array
    {
        $drive = $this->pages->driveOf($actor, $input->id);

        return $this->retryLockNotAvailable(
            fn (): array => $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $input, $request): array {
            [$node] = $this->inspector->visible($db, $actor, $drive, [$input->id], $request);
            if ($node['kind'] !== 'document') {
                throw new NotFoundHttpException();
            }

            // A working copy can exist before its first checkpoint. An explicit pin may never fall back to it.
            $query = $db->table('files.v_documents as d')
                ->where('d.tenant_id', $actor->scope->scopeId)->where('d.node_id', $input->id)
                ->select(['d.type', 'd.current_revision_id', 'd.state_version', 'd.checkpoint_state_version']);
            $pinned = $input->revisionId !== null;
            if ($pinned) {
                $query->join('files.v_document_revisions as r', static fn (JoinClause $join) => $join
                    ->on('r.tenant_id', 'd.tenant_id')->on('r.document_id', 'd.id'))
                    ->join('files.v_document_revision_pins as p', static fn (JoinClause $join) => $join
                        ->on('p.tenant_id', 'r.tenant_id')->on('p.document_id', 'r.document_id')->on('p.revision_id', 'r.id'))
                    ->where('r.id', $input->revisionId)->where('r.status', 'committed')
                    ->where(static fn (Builder $q) => $q->whereNull('p.expires_at')->orWhereRaw('p.expires_at > statement_timestamp()'))
                    ->addSelect(['r.id as pin', 'r.state_version as pin_version', 'r.type as pin_type']);
            }
            $row = $query->first() ?? throw new NotFoundHttpException();
            [$current] = $this->inspector->visible($db, $actor, $drive, [$input->id], $request);
            if ($current['etag'] !== $node['etag']) {
                throw new NotFoundHttpException();
            }

            $type = $pinned ? $row->pin_type : $row->type;
            $abilities = $current['abilities'];
            $editable = !$pinned && $abilities['edit'] && in_array($type, ['vaulter/rich-text', SpreadsheetDocumentType::KEY], true);
            $capabilities = ['read'];
            if ($editable) {
                $capabilities[] = 'redact';
            }
            if ($abilities['download'] && $type === 'vaulter/rich-text') {
                $capabilities[] = 'export';
            }
            if ($editable && $type === 'vaulter/rich-text' && $row->current_revision_id !== null
                && $row->checkpoint_state_version === $row->state_version) {
                $capabilities[] = 'review';
            }

            return [
                'kind' => 'document',
                'nodeId' => $input->id,
                'type' => $type,
                'mode' => $pinned ? 'pin' : 'head',
                'version' => (int) ($pinned ? $row->pin_version : $row->state_version),
                'head' => ['revisionId' => $row->current_revision_id, 'version' => (int) $row->state_version,
                    'checkpointVersion' => (int) $row->checkpoint_state_version],
                'pin' => $pinned ? ['revisionId' => $row->pin, 'version' => (int) $row->pin_version] : null,
                'capabilities' => $capabilities,
            ];
            }),
        );
    }

    /**
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function retryLockNotAvailable(callable $call): mixed
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $call();
            } catch (QueryException $e) {
                $sqlState = $e->errorInfo[0] ?? $e->getCode();
                if ($sqlState !== '55P03' || $attempt >= 25) {
                    throw $e;
                }
                usleep(random_int(50_000, 120_000));
            }
        }
    }
}
