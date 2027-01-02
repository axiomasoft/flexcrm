<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium;

use Billium\Laravel\Wire\SignedTransport;
use Flex\Kernel\Json\JcsCanonicalizer;
use Illuminate\Http\Client\Factory;
use RuntimeException;

final readonly class BilliumLedgerConnection
{
    public SignedTransport $transport;
    public string $tenant;
    /** @var array{sellerRef:string,installationRef:string,environment:string} */
    public array $scope;
    /** @var array<string,array{billingAccountRef:string,customerRef:string,sourceAuthority:string}> */
    public array $accounts;

    /** @param array<string,mixed> $config */
    public function __construct(Factory $http, array $config, string $environment)
    {
        $config['environment'] = $environment;
        foreach (['origin', 'tenant', 'installation_ref', 'seller_ref', 'environment', 'accounts_file', 'client_kid',
            'client_seed_file', 'server_kid', 'server_key_hex'] as $name) {
            if (!is_string($config[$name] ?? null) || trim($config[$name]) === '') {
                throw new RuntimeException("Missing Billium ledger configuration: {$name}.");
            }
        }
        $this->tenant = $config['tenant'];
        $this->scope = [
            'sellerRef' => $config['seller_ref'], 'installationRef' => $config['installation_ref'], 'environment' => $environment,
        ];
        $raw = (new JcsCanonicalizer())->canonicalize(self::readFile($config['accounts_file']), true);
        $accounts = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($accounts) || array_is_list($accounts)) {
            throw new RuntimeException('Invalid Billium account bindings.');
        }
        foreach ($accounts as $account => $binding) {
            if (!is_string($account) || !is_array($binding) || !is_string($binding['billingAccountRef'] ?? null)
                || !is_string($binding['customerRef'] ?? null) || !is_string($binding['sourceAuthority'] ?? null)) {
                throw new RuntimeException('Incomplete Billium account binding.');
            }
        }
        $this->accounts = $accounts;
        $this->transport = new SignedTransport(
            $http, $config['origin'], $config['client_kid'], trim(self::readFile($config['client_seed_file'])),
            $config['server_kid'], $config['server_key_hex'], $config,
        );
    }

    private static function readFile(string $file): string
    {
        if (!str_starts_with($file, '/') || !is_file($file) || !is_readable($file) || ($bytes = file_get_contents($file)) === false) {
            throw new RuntimeException('Billium requires a readable local configuration file.');
        }

        return $bytes;
    }
}
