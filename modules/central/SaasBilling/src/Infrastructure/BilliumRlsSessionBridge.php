<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure;

use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Database\RlsSessionContext;
use Closure;
use FlexCrm\Modules\SaasBilling\Contracts\BillingScopeReference;
use FlexCrm\Modules\SaasBilling\Contracts\RlsContextScopePort;
use FlexCrm\Modules\SaasBilling\Domain\BillingAdmissionDeniedException;
use Illuminate\Database\Connection;

final readonly class BilliumRlsSessionBridge implements RlsContextScopePort
{
    public function __construct(
        private BillingConnections $connections,
        private CallerContext $callers,
        private string $environment,
    ) {}

    public function read(BillingScopeReference $scope, Closure $query): mixed
    {
        $db = $this->connections->billing();
        $this->connections->assertRoot();
        $caller = $this->callers->current();
        $namespace = $scope->intentOwnerNamespace;
        if ($caller->installationRef !== $scope->installationRef || $caller->sellerRef !== $scope->sellerRef
            || $caller->environment !== $scope->environment || $scope->environment !== $this->environment
            || ($namespace !== null && !in_array($namespace, $caller->intentOwnerNamespaces, true))) {
            throw new BillingAdmissionDeniedException('Billing scope is outside the authenticated caller grants.');
        }

        return $db->transaction(static function (Connection $db) use ($caller, $namespace, $query): mixed {
            $db->statement('SET TRANSACTION READ ONLY');
            // Explicitly clear the optional namespace for reads that do not select one.
            RlsSessionContext::apply($db, $caller, ['billium.intent_owner_namespace' => $namespace ?? '']);

            return $query($db);
        });
    }
}
