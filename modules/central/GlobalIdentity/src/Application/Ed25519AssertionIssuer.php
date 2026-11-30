<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application;

use FlexCrm\Modules\GlobalIdentity\Application\Services\Ed25519AssertionService;
use FlexCrm\Modules\GlobalIdentity\Contracts\RevocationProof;
use FlexCrm\Modules\GlobalIdentity\Contracts\SignedIdentityTokens;

final readonly class Ed25519AssertionIssuer
{
    public const TTL = Ed25519AssertionService::TTL;

    private Ed25519AssertionService $service;

    public function __construct(
        SignedIdentityTokens $tokens,
        RevocationProof $proof,
    ) {
        $this->service = new Ed25519AssertionService($tokens, $proof);
    }

    /** @return array{kid: string, key: string} */
    public function prepare(): array
    {
        return $this->service->prepare();
    }

    /**
     * @param  array{kid: string, key: string}  $signingKey
     * @param  array<string, mixed>  $scope
     */
    public function issue(
        array $signingKey,
        string $identity,
        string $account,
        int $globalEpoch,
        int $accountEpoch,
        int $policyEpoch,
        int $now,
        array $scope = [],
    ): string {
        return $this->service->issue($signingKey, $identity, $account, $globalEpoch, $accountEpoch, $policyEpoch, $now, $scope);
    }

    /** @return array<string, mixed> */
    public function verify(string $token, string $account, int $now): array
    {
        return $this->service->verify($token, $account, $now);
    }
}
