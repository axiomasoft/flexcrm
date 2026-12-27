<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Persistence;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SiblingConnectionStatusProjection;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use Illuminate\Database\ConnectionInterface;
use JsonException;

/**
 * PostgreSQL-backed implementation of `sibling.connection.status` (`C74-BLK-02` / `DEV-C74-04`).
 *
 * Calls `integration.aifina_sibling_connection_status_v1(?::uuid, ?::uuid)` (`SECURITY DEFINER`,
 * pinned `search_path`, strict `S08` tenant/company binding) and `PgInstalledAppRepository::findBySlug()`
 * inside the caller's active scoped DB transaction.
 */
final readonly class PgSiblingConnectionStatusProjection implements SiblingConnectionStatusProjection
{
    public function __construct(
        private ConnectionInterface $db,
        private PgInstalledAppRepository $apps,
    ) {}

    public function load(string $accountId, string $companyId): array
    {
        $app = $this->apps->findBySlug($accountId, AiFinaFederatedModule::APP_SLUG);

        $row = $this->db->selectOne(
            'SELECT integration.aifina_sibling_connection_status_v1(?::uuid, ?::uuid) AS snapshot',
            [$accountId, $companyId],
        );

        $raw = is_object($row) ? ($row->snapshot ?? null) : (is_array($row) ? ($row['snapshot'] ?? null) : null);
        if (is_string($raw)) {
            try {
                $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new DomainProblem(
                    category: ProblemCategory::Internal,
                    errorCode: 'aifina.connection_projection_invalid',
                    detail: 'Malformed JSON returned by integration.aifina_sibling_connection_status_v1.',
                    httpStatusOverride: 500,
                );
            }
        } elseif (is_array($raw)) {
            $decoded = $raw;
        } else {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'aifina.connection_projection_unavailable',
                detail: 'sibling.connection.status projection returned no row.',
                httpStatusOverride: 503,
            );
        }

        if (! is_array($decoded)) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'aifina.connection_projection_invalid',
                detail: 'sibling.connection.status projection must decode to an object.',
                httpStatusOverride: 500,
            );
        }

        $pairBindings = is_array($decoded['pair_bindings'] ?? null)
            ? array_values(array_filter($decoded['pair_bindings'], is_array(...)))
            : [];
        $syncIntents = is_array($decoded['sync_intents'] ?? null)
            ? array_values(array_filter($decoded['sync_intents'], is_array(...)))
            : [];
        $recon = is_array($decoded['local_reconciliation_position'] ?? null)
            ? $decoded['local_reconciliation_position']
            : null;
        $rawWarnings = is_array($decoded['warnings'] ?? null) ? $decoded['warnings'] : [];
        $warnings = [];
        foreach ($rawWarnings as $w) {
            if (is_string($w) && trim($w) !== '') {
                $warnings[] = trim($w);
            }
        }

        return [
            'app' => $app,
            'pair_bindings' => $pairBindings,
            'sync_intents' => $syncIntents,
            'local_reconciliation_position' => $recon,
            'has_unknown_o4' => ($decoded['has_unknown_o4'] ?? false) === true,
            'unfinished_intent_count' => is_int($decoded['unfinished_intent_count'] ?? null)
                ? max(0, $decoded['unfinished_intent_count'])
                : 0,
            'q4_verified' => ($decoded['q4_verified'] ?? false) === true,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }
}
