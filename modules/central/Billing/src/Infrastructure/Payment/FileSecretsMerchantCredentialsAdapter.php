<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Payment;

use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Runtime\FileSecrets;
use FlexCrm\Modules\Billing\Contracts\BillingScopeContext;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Modules\Billing\Domain\Problems\BillingProblems;
use Illuminate\Database\DatabaseManager;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * File-mounted PSP / KKT merchant credential store scoped to the active `BillingScope`.
 */
final readonly class FileSecretsMerchantCredentialsAdapter
{
    public function __construct(
        private DatabaseManager $databases,
        private BillingScopeContext $scopes,
        private string $directory = '/run/secrets/central/billing',
    ) {}

    public function assertScope(?BillingScope $scope = null): BillingScope
    {
        BillingScope::assertRoot($this->databases);
        $current = $this->scopes->current();
        if ($scope !== null && ($current->installationRef !== $scope->installationRef
            || $current->sellerRef !== $scope->sellerRef
            || $current->environment !== $scope->environment)) {
            throw BillingProblems::admissionDenied('Driver scope is outside the authenticated billing scope.');
        }

        return $current;
    }

    /** @return array{url: string, token: string, responseKey: string, continuityProofRef: string} */
    public function endpoint(
        BillingScope $scope,
        string $locator,
        string $revisionRef,
        string $accountRef,
        string $credentialVersionRef,
        string $purpose,
        string $channel,
    ): array {
        $this->assertScope($scope);
        $secret = $this->merchantSecret($locator, $scope, $revisionRef, $accountRef, $credentialVersionRef, $purpose);
        $continuity = self::field($secret, 'continuityProofRef');
        $channelCfg = is_array($secret['endpoints'][$channel] ?? null) ? $secret['endpoints'][$channel] : [];
        $url = self::field($channelCfg, 'url');
        $parsed = parse_url($url);
        if (!is_array($parsed) || ($parsed['scheme'] ?? '') !== 'https' || empty($parsed['host'])
            || isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['query']) || isset($parsed['fragment'])
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('Merchant endpoint requires a configured HTTPS URL.');
        }
        $token = self::field($channelCfg, 'token');
        if (preg_match('/\A[\x21-\x7e]+\z/', $token) !== 1) {
            throw new RuntimeException('Merchant endpoint token is invalid.');
        }

        return [
            'url' => $url,
            'token' => $token,
            'responseKey' => self::key($channelCfg, 'responseHmacKey'),
            'continuityProofRef' => $continuity,
        ];
    }

    public function proofKey(BillingScope $scope, string $revisionRef, string $accountRef, string $purpose): string
    {
        $this->assertScope($scope);
        $namespace = $scope->intentOwnerNamespaces[0] ?? 'saas-billing';
        $identity = json_encode([
            $scope->installationRef, $scope->sellerRef, $scope->environment,
            $namespace, $revisionRef, $accountRef,
        ], JSON_THROW_ON_ERROR);
        $secret = $this->read(new FileSecrets($this->directory.'/proof'), hash('sha256', $identity).'.json');

        return self::key($secret, $purpose);
    }

    /** @return array<string, mixed> */
    private function merchantSecret(
        string $locator,
        BillingScope $scope,
        string $revision,
        string $account,
        string $version,
        string $purpose,
    ): array {
        if (preg_match('~\Asecret://([a-z0-9_-]+)/([a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*)\z~', $locator, $parts) !== 1) {
            throw BillingProblems::admissionDenied('Invalid mounted merchant SecretRef.');
        }
        $secret = $this->read(new FileSecrets($this->directory.'/'.$parts[1]), hash('sha256', $parts[2]).'.json');
        $identity = [
            'installationRef' => $scope->installationRef,
            'sellerRef' => $scope->sellerRef,
            'environment' => $scope->environment,
            'merchantRevisionRef' => $revision,
            'merchantAccountRef' => $account,
            'credentialVersionRef' => $version,
        ];
        foreach ($identity as $key => $value) {
            if (($secret[$key] ?? null) !== $value) {
                throw BillingProblems::admissionDenied('Merchant credential mount does not match the frozen route.');
            }
        }
        if (!is_array($secret['purposes'] ?? null) || !in_array($purpose, $secret['purposes'], true)) {
            throw BillingProblems::admissionDenied('Merchant credential purpose is outside the mounted grants.');
        }

        return $secret;
    }

    /** @return array<string, mixed> */
    private function read(FileSecrets $mount, string $file): array
    {
        try {
            $json = $mount->read($file);
            $canonical = (new JcsCanonicalizer())->canonicalize($json, zeroFloat: true);
            $object = json_decode($canonical, true, 24, JSON_THROW_ON_ERROR);
            if (is_array($object) && !array_is_list($object)) {
                return $object;
            }
        } catch (Throwable) {
            // Exceptions from mounted input can include secret material.
        }

        throw BillingProblems::admissionDenied('Merchant secret mount is missing or invalid.');
    }

    /** @param array<string, mixed> $data */
    private static function field(#[SensitiveParameter] array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : throw BillingProblems::admissionDenied('Merchant secret field is missing.');
    }

    /** @param array<string, mixed> $data */
    private static function key(#[SensitiveParameter] array $data, string $field): string
    {
        $key = base64_decode(self::field($data, $field), true);

        return is_string($key) && strlen($key) >= 32 ? $key : throw BillingProblems::admissionDenied('Merchant proof key is invalid.');
    }
}
