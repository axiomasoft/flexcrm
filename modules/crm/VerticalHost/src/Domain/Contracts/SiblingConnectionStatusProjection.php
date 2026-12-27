<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Contracts;

use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;

/**
 * Live read projection port for `sibling.connection.status` (`C74-BLK-02` / `DEV-C74-04`).
 *
 * Returns real tenant-scoped state from `mod.installed_apps` and
 * `integration.aifina_sibling_connection_status_v1` with zero credentials or requisites.
 */
interface SiblingConnectionStatusProjection
{
    /**
     * @return array{
     *   app: ?InstalledApp,
     *   pair_bindings: list<array<string, mixed>>,
     *   sync_intents: list<array<string, mixed>>,
     *   local_reconciliation_position: ?array<string, mixed>,
     *   has_unknown_o4: bool,
     *   unfinished_intent_count: int,
     *   q4_verified: bool,
     *   warnings: list<string>
     * }
     */
    public function load(string $accountId, string $companyId): array;
}
