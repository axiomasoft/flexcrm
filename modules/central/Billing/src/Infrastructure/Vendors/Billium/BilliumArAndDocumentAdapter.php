<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium;

use Billium\Collection\Contracts\ConsentBindingService;
use Billium\Collection\Contracts\DunningCaseService;
use Billium\Collection\Contracts\DunningPolicyService;
use Billium\Contracts\Contracts\MoneyMath;
use Billium\Core\Contracts\Runner\OperationRunner;
use Billium\Documents\Contracts\DocumentCorrectionService;
use Billium\Documents\Contracts\DocumentFinalizationService;
use Billium\Documents\Contracts\DocumentTaxArithmetic;
use Billium\Documents\Contracts\DocumentTaxSnapshotPort;
use Billium\Documents\Contracts\LegalDocumentIssuer;
use Billium\Execution\Contracts\AuthorizationCommands;
use Billium\Execution\Contracts\CallbackCustody;
use Billium\Execution\Contracts\DispatchEgress;
use Billium\Execution\Data\DispatchTicket;
use Billium\Execution\Data\DriverRequest;
use Billium\Execution\Data\ProviderLookupResult;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Billing\Domain\Contracts\InvoiceRepository;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;
use stdClass;

/**
 * Live `Billium` AR invoice, dunning, legal document, and execution egress adapter on `'control_plane'` (`ADR-N22`, `S04`, `S21`).
 *
 * Responsibilities:
 * - Persists Control Plane AR invoices (`billing.billium_ar_invoices`) with zero-float integer minor units.
 * - Rolls back ONLY the overdue mid-cycle addon revision in `entitlements.trf_assignment_revisions`
 *   upon B2B dunning failure (`DunningCaseService`), keeping `plan:base` and other paid slots active.
 * - Verifies pre-PSP `entitlements.trf_grant_freezes` (`state = 'frozen'`) prior to refund execution.
 * - Enforces `S04` transaction boundary fence at `DispatchEgress::invoke()`.
 *
 * @phpstan-import-type InvoiceRecord from InvoiceRepository
 */
final readonly class BilliumArAndDocumentAdapter implements DispatchEgress, InvoiceRepository
{
    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $connection
     */
    public function __construct(
        private ConnectionInterface|Closure $connection,
        private ?MoneyMath $moneyMath = null,
        private ?OperationRunner $operationRunner = null,
        private ?DocumentFinalizationService $documentFinalization = null,
        private ?DocumentCorrectionService $documentCorrection = null,
        private ?DocumentTaxArithmetic $documentTaxArithmetic = null,
        private ?DocumentTaxSnapshotPort $documentTaxSnapshot = null,
        private ?LegalDocumentIssuer $legalDocumentIssuer = null,
        private ?DunningCaseService $dunningCases = null,
        private ?DunningPolicyService $dunningPolicies = null,
        private ?ConsentBindingService $consentBindings = null,
        private ?AuthorizationCommands $authorizationCommands = null,
        private ?CallbackCustody $callbackCustody = null,
    ) {}

    public function invoke(DispatchTicket $ticket, DriverRequest $request, Closure $send): ProviderLookupResult
    {
        $db = $this->db();
        if ($db->transactionLevel() > 0) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'billing.egress_inside_transaction_forbidden',
                detail: sprintf('Billium DispatchEgress for ticket "%s" must execute strictly outside DB transactions (S04).', $ticket->attemptId),
                context: ['driver_id' => $request->driverId],
                httpStatusOverride: 409,
            );
        }

        return $send();
    }

    public function createInvoice(array $invoice): array
    {
        $db = $this->db();
        $linesJson = json_encode($invoice['lines_json'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $row = $db->selectOne(
            <<<'SQL'
            INSERT INTO billing.billium_ar_invoices (
                id,
                account_id,
                seller_ref,
                environment,
                quote_id,
                slot_key,
                assignment_revision_id,
                currency,
                status,
                buyer_kind,
                payment_method,
                total_net_minor,
                total_vat_minor,
                total_gross_minor,
                lines_json,
                due_at,
                settled_at,
                voided_at
            ) VALUES (
                CAST(? AS uuid),
                CAST(? AS uuid),
                ?,
                ?,
                CAST(? AS uuid),
                ?,
                CAST(? AS uuid),
                ?,
                ?,
                ?,
                ?,
                ?,
                ?,
                ?,
                CAST(? AS jsonb),
                CAST(? AS timestamptz),
                CAST(? AS timestamptz),
                CAST(? AS timestamptz)
            )
            RETURNING *
            SQL,
            [
                (string) $invoice['id'],
                (string) $invoice['account_id'],
                (string) ($invoice['seller_ref'] ?? 'flexcrm'),
                (string) ($invoice['environment'] ?? 'live'),
                $invoice['quote_id'] ?? null,
                $invoice['slot_key'] ?? null,
                $invoice['assignment_revision_id'] ?? null,
                (string) ($invoice['currency'] ?? 'RUB'),
                (string) ($invoice['status'] ?? 'pending'),
                (string) ($invoice['buyer_kind'] ?? 'b2b'),
                (string) ($invoice['payment_method'] ?? 'bank_wire'),
                (int) $invoice['total_net_minor'],
                (int) $invoice['total_vat_minor'],
                (int) $invoice['total_gross_minor'],
                $linesJson,
                $invoice['due_at'] ?? null,
                $invoice['settled_at'] ?? null,
                $invoice['voided_at'] ?? null,
            ],
            false,
        );

        if ($row === null) {
            throw new RuntimeException('Failed to insert AR invoice into billing.billium_ar_invoices.');
        }

        return $this->hydrateInvoice($row);
    }

    public function findInvoice(string $accountId, string $invoiceId): ?array
    {
        $row = $this->db()->selectOne(
            <<<'SQL'
            SELECT *
              FROM billing.billium_ar_invoices
             WHERE id = CAST(? AS uuid)
               AND account_id = CAST(? AS uuid)
            SQL,
            [$invoiceId, $accountId],
            false,
        );

        return $row === null ? null : $this->hydrateInvoice($row);
    }

    public function markSettled(string $accountId, string $invoiceId, DateTimeImmutable $settledAt): array
    {
        $settledSql = $settledAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');

        $row = $this->db()->selectOne(
            <<<'SQL'
            UPDATE billing.billium_ar_invoices
               SET status = 'settled',
                   settled_at = CAST(? AS timestamptz)
             WHERE id = CAST(? AS uuid)
               AND account_id = CAST(? AS uuid)
               AND status IN ('pending', 'unpaid', 'net_terms_accepted', 'settled')
            RETURNING *
            SQL,
            [$settledSql, $invoiceId, $accountId],
            false,
        );

        if ($row === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'billing.invoice_not_settleable',
                detail: 'Invoice not found or cannot transition to settled.',
                context: ['account_id' => $accountId, 'invoice_id' => $invoiceId],
                httpStatusOverride: 409,
            );
        }

        return $this->hydrateInvoice($row);
    }

    public function voidUnpaidInvoice(string $accountId, string $invoiceId, DateTimeImmutable $voidedAt): bool
    {
        $voidedSql = $voidedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');

        $affected = $this->db()->update(
            <<<'SQL'
            UPDATE billing.billium_ar_invoices
               SET status = 'void',
                   voided_at = CAST(? AS timestamptz)
             WHERE id = CAST(? AS uuid)
               AND account_id = CAST(? AS uuid)
               AND status IN ('unpaid', 'pending')
            SQL,
            [$voidedSql, $invoiceId, $accountId],
        );

        return $affected > 0;
    }

    public function markOverdue(string $accountId, string $invoiceId, DateTimeImmutable $overdueAt): array
    {
        $overdueSql = $overdueAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');

        $row = $this->db()->selectOne(
            <<<'SQL'
            UPDATE billing.billium_ar_invoices
               SET status = 'overdue',
                   due_at = COALESCE(due_at, CAST(? AS timestamptz))
             WHERE id = CAST(? AS uuid)
               AND account_id = CAST(? AS uuid)
            RETURNING *
            SQL,
            [$overdueSql, $invoiceId, $accountId],
            false,
        );

        if ($row === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'billing.invoice_not_found',
                detail: 'AR invoice not found for dunning transition.',
                context: ['account_id' => $accountId, 'invoice_id' => $invoiceId],
                httpStatusOverride: 404,
            );
        }

        return $this->hydrateInvoice($row);
    }

    /**
     * Rolls back ONLY the overdue mid-cycle addon revision in `entitlements.trf_assignment_revisions`,
     * leaving `plan:base` (`plan`) and all other paid slots untouched (`ADR-N22`, `ADR-N23`).
     */
    public function rollbackOverdueAddonRevision(
        string $accountId,
        string $addonSlotKey,
        string $addonRevisionId,
        ?DateTimeImmutable $closedAt = null,
    ): bool {
        if ($addonSlotKey === 'plan:base' || $addonSlotKey === 'plan') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'billing.base_plan_not_addon_rollback_target',
                detail: 'B2B mid-cycle addon dunning rollback must never close plan:base.',
                context: ['account_id' => $accountId, 'slot_key' => $addonSlotKey],
                httpStatusOverride: 422,
            );
        }

        $effectiveClose = ($closedAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.u\Z');

        $affected = $this->db()->update(
            <<<'SQL'
            UPDATE entitlements.trf_assignment_revisions
               SET closed_by_revision = revision + 1,
                   valid = pg_catalog.tstzrange(
                       pg_catalog.lower(valid),
                       GREATEST(pg_catalog.lower(valid) + interval '1 second', CAST(? AS timestamptz)),
                       '[)'
                   )
             WHERE id = CAST(? AS uuid)
               AND slot = ?
               AND slot NOT IN ('plan:base', 'plan')
               AND (subject_ref ->> 'external_id') = ?
               AND closed_by_revision IS NULL
            SQL,
            [$effectiveClose, $addonRevisionId, $addonSlotKey, $accountId],
        );

        return $affected > 0;
    }

    /**
     * Verifies that `entitlements.trf_grant_freezes` holds an active `state = 'frozen'` row
     * for the target grant and refund command BEFORE any `Возврат прихода` KKT receipt is emitted.
     */
    public function hasActiveGrantFreeze(
        string $accountId,
        string $grantId,
        string $refundCommandId,
    ): bool {
        $row = $this->db()->selectOne(
            <<<'SQL'
            SELECT 1 AS frozen_ok
              FROM entitlements.trf_grant_freezes
             WHERE account_id = CAST(? AS uuid)
               AND grant_id = CAST(? AS uuid)
               AND refund_command_id = CAST(? AS uuid)
               AND state = 'frozen'
             LIMIT 1
            SQL,
            [$accountId, $grantId, $refundCommandId],
            false,
        );

        return $row !== null;
    }

    /**
     * Exposes wired live `Billium\*` SPI collaborators for contract diagnostics.
     *
     * @return array<string, object|null>
     */
    public function spiCollaborators(): array
    {
        return [
            'money_math' => $this->moneyMath,
            'operation_runner' => $this->operationRunner,
            'document_finalization' => $this->documentFinalization,
            'document_correction' => $this->documentCorrection,
            'document_tax_arithmetic' => $this->documentTaxArithmetic,
            'document_tax_snapshot' => $this->documentTaxSnapshot,
            'legal_document_issuer' => $this->legalDocumentIssuer,
            'dunning_cases' => $this->dunningCases,
            'dunning_policies' => $this->dunningPolicies,
            'consent_bindings' => $this->consentBindings,
            'authorization_commands' => $this->authorizationCommands,
            'callback_custody' => $this->callbackCustody,
        ];
    }

    private function db(): ConnectionInterface
    {
        return $this->connection instanceof Closure ? ($this->connection)() : $this->connection;
    }

    /**
     * @return InvoiceRecord
     */
    private function hydrateInvoice(stdClass|array $raw): array
    {
        /** @var array<string, mixed> $data */
        $data = is_array($raw) ? $raw : (array) $raw;

        /** @var list<array<string, mixed>> $lines */
        $lines = is_string($data['lines_json'] ?? null)
            ? json_decode($data['lines_json'], true, 512, JSON_THROW_ON_ERROR)
            : (is_array($data['lines_json'] ?? null) ? array_values($data['lines_json']) : []);

        return [
            'id' => (string) $data['id'],
            'account_id' => (string) $data['account_id'],
            'seller_ref' => (string) $data['seller_ref'],
            'environment' => (string) $data['environment'],
            'quote_id' => isset($data['quote_id']) ? (string) $data['quote_id'] : null,
            'slot_key' => isset($data['slot_key']) ? (string) $data['slot_key'] : null,
            'assignment_revision_id' => isset($data['assignment_revision_id']) ? (string) $data['assignment_revision_id'] : null,
            'currency' => trim((string) $data['currency']),
            'status' => (string) $data['status'],
            'buyer_kind' => (string) $data['buyer_kind'],
            'payment_method' => (string) $data['payment_method'],
            'total_net_minor' => (int) $data['total_net_minor'],
            'total_vat_minor' => (int) $data['total_vat_minor'],
            'total_gross_minor' => (int) $data['total_gross_minor'],
            'lines_json' => $lines,
            'due_at' => isset($data['due_at']) ? (string) $data['due_at'] : null,
            'settled_at' => isset($data['settled_at']) ? (string) $data['settled_at'] : null,
            'voided_at' => isset($data['voided_at']) ? (string) $data['voided_at'] : null,
            'created_at' => (string) $data['created_at'],
        ];
    }
}
