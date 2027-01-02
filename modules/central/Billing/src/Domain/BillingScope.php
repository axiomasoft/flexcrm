<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain;

use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use LogicException;
use PDO;

/**
 * Immutable FlexCRM control-plane billing scope for calls to standalone Rust Billium.
 */
final readonly class BillingScope
{
    /**
     * @param list<string> $sourceAuthorities
     * @param list<string> $intentOwnerNamespaces
     * @param list<string> $permissions
     */
    public function __construct(
        public string $tenantId,
        public string $installationRef,
        public string $sellerRef,
        public string $environment,
        public string $actorRef = 'system:billing',
        public array $sourceAuthorities = [],
        public array $intentOwnerNamespaces = ['saas-billing'],
        public array $permissions = [],
    ) {
        if ($this->installationRef === '' || $this->sellerRef === ''
            || !in_array($this->environment, ['test', 'live'], true)) {
            throw new InvalidArgumentException('Billing requires non-empty installationRef, sellerRef and test|live environment.');
        }
    }

    /** @param array<string, mixed> $config */
    public static function fromConfig(array $config): self
    {
        $tenant = (string) ($config['tenant'] ?? '');
        $installation = (string) ($config['installation_ref'] ?? '');
        $seller = (string) ($config['seller_ref'] ?? '');
        $environment = (string) ($config['environment'] ?? '');
        $actor = (string) ($config['actor_ref'] ?? 'system:billing');
        /** @var list<string> $sources */
        $sources = array_values(array_filter((array) ($config['source_authorities'] ?? []), 'is_string'));
        /** @var list<string> $owners */
        $owners = array_values(array_filter((array) ($config['intent_owner_namespaces'] ?? ['saas-billing']), 'is_string'));
        /** @var list<string> $permissions */
        $permissions = array_values(array_filter((array) ($config['permissions'] ?? []), 'is_string'));

        return new self($tenant, $installation, $seller, $environment, $actor, $sources, $owners, $permissions);
    }

    public static function assertRoot(DatabaseManager $databases): void
    {
        foreach ($databases->getConnections() as $connection) {
            $pdo = $connection->getRawPdo();
            if ($connection->transactionLevel() !== 0 || ($pdo instanceof PDO && $pdo->inTransaction())) {
                throw new LogicException('Billing operations require transaction level zero.');
            }
        }
    }
}
