<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Payment;

use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Execution\Contracts\MerchantCredentials;
use Billium\Execution\Data\ExecutionScope;
use Billium\Execution\Data\MerchantRevision;
use Billium\Execution\Data\ResolvedCredentials;
use DateTimeImmutable;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\SaasBilling\Application\VerifyAdmissionTokenHandler;
use FlexCrm\Modules\SaasBilling\Domain\BillingAdmissionDeniedException;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;
use FlexCrm\Modules\SaasBilling\Infrastructure\BilliumOperationRunnerAdapter;
use Illuminate\Database\DatabaseManager;
use Psr\Clock\ClockInterface;
use RuntimeException;
use SensitiveParameter;
use Throwable;

final readonly class FileSecretsMerchantCredentialsAdapter implements MerchantCredentials
{
    public function __construct(
        private DatabaseManager $databases,
        private CallerContext $callers,
        private VerifyAdmissionTokenHandler $admission,
        private ClockInterface $clock,
        private string $directory = '/run/secrets/central/billing',
    ) {}

    public function assertAdmitted(?ExecutionScope $scope = null, bool $effect = false): DateTimeImmutable
    {
        $billingScope = $this->callerScope($scope);
        try {
            return $this->admission->handle($billingScope, 'active')['expiresAt'];
        } catch (BillingAdmissionDeniedException $failure) {
            if ($effect) {
                throw $failure;
            }

            return $this->admission->handle($billingScope, 'recovery')['expiresAt'];
        }
    }

    public function resolve(MerchantRevision $revision, string $purpose): ResolvedCredentials
    {
        $expiresAt = $this->assertAdmitted($revision->scope, in_array($purpose, ['new', 'refund', 'authorize', 'capture', 'void_authorization'], true));
        $secret = $this->merchantSecret($revision->credentialRef->locator, $revision->scope, $revision->revisionRef,
            $revision->merchantAccountRef, $revision->credentialVersionRef, $purpose);

        return new ResolvedCredentials($revision->merchantAccountRef, $revision->credentialVersionRef,
            $revision->credentialRef, $purpose, $expiresAt, self::field($secret, 'continuityProofRef'));
    }

    private function callerScope(?ExecutionScope $scope): BillingScope
    {
        BilliumOperationRunnerAdapter::assertRoot($this->databases);
        $caller = $this->callers->current();
        if ($scope !== null && ($caller->installationRef !== $scope->installationRef || $caller->sellerRef !== $scope->sellerRef
            || $caller->environment !== $scope->environment || !in_array($scope->intentOwnerNamespace, $caller->intentOwnerNamespaces, true))) {
            throw new BillingAdmissionDeniedException('Driver scope is outside the authenticated caller grants.');
        }
        return new BillingScope($caller->installationRef, $caller->sellerRef, $caller->environment, $scope?->intentOwnerNamespace);
    }

    /** @return array{url: string, token: string, responseKey: string} */
    public function endpoint(
        ExecutionScope $scope,
        string $revisionRef,
        string $accountRef,
        ResolvedCredentials $credentials,
        string $channel,
    ): array {
        $this->callerScope($scope);
        if ($accountRef !== $credentials->merchantAccountRef || $credentials->expiresAt <= $this->clock->now()) {
            throw new BillingAdmissionDeniedException('Merchant credential scope has changed or expired.');
        }
        $secret = $this->merchantSecret($credentials->secretRef->locator, $scope, $revisionRef, $accountRef,
            $credentials->credentialVersionRef, $credentials->purpose);
        if ($credentials->continuityProofRef !== self::field($secret, 'continuityProofRef')) {
            throw new BillingAdmissionDeniedException('Merchant credential continuity has changed.');
        }
        $url = self::field($secret['endpoints'][$channel] ?? [], 'url');
        $parsed = parse_url($url);
        if (!is_array($parsed) || ($parsed['scheme'] ?? '') !== 'https' || empty($parsed['host'])
            || isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['query']) || isset($parsed['fragment'])
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('Merchant endpoint requires a configured HTTPS URL.');
        }
        $token = self::field($secret['endpoints'][$channel], 'token');
        if (preg_match('/\A[\x21-\x7e]+\z/', $token) !== 1) {
            throw new RuntimeException('Merchant endpoint token is invalid.');
        }

        return ['url' => $url, 'token' => $token, 'responseKey' => self::key($secret['endpoints'][$channel], 'responseHmacKey')];
    }

    public function proofKey(ExecutionScope $scope, string $revisionRef, string $accountRef, string $purpose): string
    {
        $this->callerScope($scope);
        $identity = json_encode([$scope->installationRef, $scope->sellerRef, $scope->environment,
            $scope->intentOwnerNamespace, $revisionRef, $accountRef], JSON_THROW_ON_ERROR);
        $secret = $this->read(new FileSecrets($this->directory.'/proof'), hash('sha256', $identity).'.json');

        return self::key($secret, $purpose);
    }

    /** @return array<string, mixed> */
    private function merchantSecret(string $locator, ExecutionScope $scope, string $revision, string $account, string $version, string $purpose): array
    {
        if (preg_match('~\Asecret://([a-z0-9_-]+)/([a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*)\z~', $locator, $parts) !== 1) {
            throw new BillingAdmissionDeniedException('Invalid mounted merchant SecretRef.');
        }
        $secret = $this->read(new FileSecrets($this->directory.'/'.$parts[1]), hash('sha256', $parts[2]).'.json');
        $identity = [...get_object_vars($scope), 'merchantRevisionRef' => $revision,
            'merchantAccountRef' => $account, 'credentialVersionRef' => $version];
        foreach ($identity as $key => $value) {
            if (($secret[$key] ?? null) !== $value) {
                throw new BillingAdmissionDeniedException('Merchant credential mount does not match the frozen route.');
            }
        }
        if (!is_array($secret['purposes'] ?? null) || !in_array($purpose, $secret['purposes'], true)) {
            throw new BillingAdmissionDeniedException('Merchant credential purpose is outside the mounted grants.');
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

        throw new BillingAdmissionDeniedException('Merchant secret mount is missing or invalid.');
    }

    private static function field(#[SensitiveParameter] array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : throw new BillingAdmissionDeniedException('Merchant secret field is missing.');
    }

    private static function key(#[SensitiveParameter] array $data, string $field): string
    {
        $key = base64_decode(self::field($data, $field), true);

        return is_string($key) && strlen($key) >= 32 ? $key : throw new BillingAdmissionDeniedException('Merchant proof key is invalid.');
    }
}
