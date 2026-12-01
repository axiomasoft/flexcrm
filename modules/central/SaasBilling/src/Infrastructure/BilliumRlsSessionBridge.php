<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure;

use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Database\RlsSessionContext;
use Billium\Core\Internal\Database\BilliumRls;
use Closure;
use FlexCrm\Modules\SaasBilling\Contracts\RlsContextScopePort;
use FlexCrm\Modules\SaasBilling\Domain\BillingAdmissionDeniedException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

final readonly class BilliumRlsSessionBridge implements RlsContextScopePort
{
    public function __construct(
        private DatabaseManager $databases,
        private CallerContext $callers,
        private string $environment,
    ) {}

    /**
     * @param array<string, list<string>> $groups
     * @param array<string, string> $parentPolicies
     */
    public static function applyPolicies(Connection $db, array $groups, array $parentPolicies): void
    {
        BilliumRls::groupA($db, $groups['A'], 'billing');
        BilliumRls::groupB($db, $groups['B'], 'billing');
        BilliumRls::groupC($db, $groups['C'], 'billing');
        BilliumRls::groupD1($db, $groups['D1'], 'billing');
        BilliumRls::groupD2a($db, $groups['D2a'], 'billing');
        BilliumRls::groupD2b($db, $groups['D2b'], 'billing');
        BilliumRls::groupD3($db, $parentPolicies, 'billing');
        BilliumRls::groupD4($db, $groups['D4'], 'billing');
    }

    public function read(
        string $installationRef,
        string $sellerRef,
        string $environment,
        ?string $intentOwnerNamespace,
        Closure $query,
    ): mixed {
        $db = $this->databases->connection('billing');
        BilliumOperationRunnerAdapter::assertRoot($this->databases);
        $caller = $this->callers->current();
        if ($caller->installationRef !== $installationRef || $caller->sellerRef !== $sellerRef
            || $caller->environment !== $environment || $environment !== $this->environment
            || ($intentOwnerNamespace !== null && !in_array($intentOwnerNamespace, $caller->intentOwnerNamespaces, true))) {
            throw new BillingAdmissionDeniedException('Billing scope is outside the authenticated caller grants.');
        }

        return $db->transaction(static function (Connection $db) use ($caller, $intentOwnerNamespace, $query): mixed {
            $db->statement('SET TRANSACTION READ ONLY');
            // Explicitly clear the optional namespace for reads that do not select one.
            RlsSessionContext::apply($db, $caller, ['billium.intent_owner_namespace' => $intentOwnerNamespace ?? '']);

            return $query($db);
        });
    }
}
