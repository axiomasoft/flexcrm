<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure;

use Closure;
use FlexCrm\Modules\Billing\Contracts\RlsContextScope;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Local read-only RLS session scope for FlexCRM-owned tables in the `billing`
 * schema (such as `billing.cp_tax_seller_profiles`).
 */
final readonly class BillingRlsScope implements RlsContextScope
{
    public function __construct(
        private DatabaseManager $databases,
        private BillingScope $scope,
    ) {}

    public function read(
        string $installationRef,
        string $sellerRef,
        string $environment,
        ?string $intentOwnerNamespace,
        Closure $query,
    ): mixed {
        BillingScope::assertRoot($this->databases);
        if ($installationRef !== $this->scope->installationRef
            || $sellerRef !== $this->scope->sellerRef
            || $environment !== $this->scope->environment) {
            throw new InvalidArgumentException('Requested RLS scope does not match authenticated billing scope.');
        }

        $db = $this->databases->connection('billing');

        return $db->transaction(static function () use ($db, $installationRef, $sellerRef, $environment, $intentOwnerNamespace, $query): mixed {
            $db->unprepared('SET TRANSACTION READ ONLY');
            $db->statement("SELECT pg_catalog.set_config('billium.installation_ref', ?, true)", [$installationRef]);
            $db->statement("SELECT pg_catalog.set_config('billium.seller_ref', ?, true)", [$sellerRef]);
            $db->statement("SELECT pg_catalog.set_config('billium.environment', ?, true)", [$environment]);
            if ($intentOwnerNamespace !== null) {
                $db->statement("SELECT pg_catalog.set_config('billium.intent_owner_namespace', ?, true)", [$intentOwnerNamespace]);
            }

            return $query($db);
        });
    }
}
