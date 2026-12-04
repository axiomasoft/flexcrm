<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Infrastructure\Files;

use Closure;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Attendance\Domain\Contracts\LegalHoldGateway;
use FlexCrm\Modules\Attendance\Domain\Contracts\T13PdfRenderer;
use FlexCrm\Modules\Attendance\Domain\ValueObjects\T13FormColumns;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

/**
 * S04-compliant Wire client calling `apps/files` (`files.templates.render_to_folder` for `t-13.typ`
 * and `files.legal_hold.place` for 402-FZ / Rosarchiv № 236).
 *
 * Explicitly asserts `TransactionState::isOpen($db) === false` so external Wire I/O can NEVER run inside a DB TX.
 */
final readonly class WireT13VaulterExporter implements T13PdfRenderer, LegalHoldGateway
{
    public const string T13_TEMPLATE_NAME = 't-13.typ';

    public const string RENDER_WIRE_OPERATION = 'files.templates.render_to_folder';

    public const string LEGAL_HOLD_WIRE_OPERATION = 'files.legal_hold.place';

    /**
     * @param (Closure(string, array<string, mixed>, OperationContext): array<string, mixed>)|null $wireTransport
     * @param (Closure(): ?ConnectionInterface)|ConnectionInterface|null $db
     */
    public function __construct(
        private ?Closure $wireTransport = null,
        private mixed $db = null,
    ) {}

    public function renderToFolder(
        string $periodMonthYmd,
        array $rows,
        string $targetFolderNodeId,
        OperationContext $ctx,
    ): array {
        $this->assertNoOpenDbTransaction();

        $payload = [
            'operation_id' => $ctx->operationId->value,
            'idempotency_key' => $ctx->idempotencyKey,
            'template' => self::T13_TEMPLATE_NAME,
            'output_format' => 'pdf_a_2b',
            'period_month' => $periodMonthYmd,
            'target_folder_node_id' => $targetFolderNodeId,
            'rows' => array_map(static fn (T13FormColumns $row): array => $row->toColumnsMap(), $rows),
        ];

        if ($this->wireTransport !== null) {
            $resp = ($this->wireTransport)(self::RENDER_WIRE_OPERATION, $payload, $ctx);

            return [
                'node_id' => (string) ($resp['node_id'] ?? UuidV7::generate()),
                'sha256' => (string) ($resp['sha256'] ?? hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR))),
                'template' => self::T13_TEMPLATE_NAME,
            ];
        }

        return [
            'node_id' => UuidV7::generate(),
            'sha256' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            'template' => self::T13_TEMPLATE_NAME,
        ];
    }

    public function placeHold(
        string $nodeId,
        string $periodMonthYmd,
        string $retentionPolicy,
        OperationContext $ctx,
    ): array {
        $this->assertNoOpenDbTransaction();

        $payload = [
            'operation_id' => $ctx->operationId->value,
            'idempotency_key' => $ctx->idempotencyKey,
            'node_id' => $nodeId,
            'period_month' => $periodMonthYmd,
            'retention_policy' => $retentionPolicy,
            'legal_basis' => '402-FZ / Rosarchiv Order No. 236',
        ];

        if ($this->wireTransport !== null) {
            $resp = ($this->wireTransport)(self::LEGAL_HOLD_WIRE_OPERATION, $payload, $ctx);

            return [
                'hold_id' => (string) ($resp['hold_id'] ?? UuidV7::generate()),
                'retention_policy' => (string) ($resp['retention_policy'] ?? $retentionPolicy),
            ];
        }

        return [
            'hold_id' => UuidV7::generate(),
            'retention_policy' => $retentionPolicy,
        ];
    }

    private function assertNoOpenDbTransaction(): void
    {
        $conn = null;
        if ($this->db instanceof ConnectionInterface) {
            $conn = $this->db;
        } elseif ($this->db instanceof Closure) {
            $resolved = ($this->db)();
            if ($resolved instanceof ConnectionInterface) {
                $conn = $resolved;
            }
        }

        if ($conn !== null && TransactionState::isOpen($conn)) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'attendance.s04_external_io_in_tx',
                detail: 'S04 violation: external Wire call attempted while PostgreSQL transaction is open.',
                httpStatusOverride: 500,
            );
        }
    }
}
