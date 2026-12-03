<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Services;

use FlexCrm\Modules\Identity\Contracts\RevocationProof;
use FlexCrm\Modules\Identity\Contracts\SignedIdentityTokens;
use FlexCrm\Modules\Identity\Domain\Identifier;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use FlexCrm\Modules\Identity\Domain\PatPolicy;

final readonly class Ed25519AssertionService
{
    public const TTL = 45;

    public function __construct(
        private SignedIdentityTokens $tokens,
        private RevocationProof $proof,
    ) {}

    /** @return array{kid: string, key: string} */
    public function prepare(): array
    {
        return $this->tokens->prepare();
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
        return $this->tokens->seal($signingKey, 'account-access+jwt', [
            'sub' => $identity,
            'aud' => $account,
            'rev_epoch' => $globalEpoch,
            'acc_rev_epoch' => $accountEpoch,
            'pol_epoch' => $policyEpoch,
            'iat' => $now,
            'exp' => $now + self::TTL,
        ] + $scope);
    }

    /** @return array<string, mixed> */
    public function verify(string $token, string $account, int $now): array
    {
        $claims = $this->tokens->open($token, 'account-access+jwt');
        $allowed = ['iss', 'sub', 'aud', 'rev_epoch', 'acc_rev_epoch', 'pol_epoch', 'iat', 'exp', 'jti'];
        if (array_key_exists('pat_id', $claims)) {
            $allowed = [...$allowed, 'pat_id', 'company_id', 'active_role_id', 'abilities'];
        } elseif (array_key_exists('support_identity_id', $claims)) {
            $allowed = [...$allowed, 'support_identity_id', 'target_identity_id', 'support_rev_epoch', 'impersonation_grant_id'];
        }
        if (array_diff(array_keys($claims), $allowed) !== []) {
            throw self::invalid();
        }
        if (($claims['aud'] ?? null) !== $account || !Identifier::valid($account)
            || !Identifier::valid($claims['sub'] ?? null) || !Identifier::valid($claims['jti'] ?? null)
            || !is_int($claims['iat'] ?? null) || !is_int($claims['exp'] ?? null)
            || $claims['iat'] > $now || $claims['exp'] <= $now || $claims['exp'] - $claims['iat'] !== self::TTL
        ) {
            throw self::invalid();
        }
        foreach (['rev_epoch', 'acc_rev_epoch', 'pol_epoch'] as $field) {
            if (!is_int($claims[$field] ?? null) || $claims[$field] < 1) {
                throw self::invalid();
            }
        }
        $identity = $claims['sub'];
        $epochs = [
            'rev:global:'.$identity => $claims['rev_epoch'],
            'rev:acc:'.$account.':'.$identity => $claims['acc_rev_epoch'],
        ];
        if (array_key_exists('pat_id', $claims)) {
            foreach (['pat_id', 'active_role_id', 'company_id'] as $field) {
                if (!Identifier::valid($claims[$field] ?? null)) {
                    throw self::invalid();
                }
            }
            try {
                PatPolicy::abilities($claims['abilities'] ?? null);
            } catch (DomainProblem) {
                throw self::invalid();
            }
            $epochs['rev:pat:'.$claims['pat_id']] = 0;
        }
        if (array_key_exists('support_identity_id', $claims)
            && (!Identifier::valid($claims['support_identity_id']) || $claims['support_identity_id'] === $identity
                || ($claims['target_identity_id'] ?? null) !== $identity
                || !Identifier::valid($claims['impersonation_grant_id'] ?? null))
        ) {
            throw self::invalid();
        }
        if (isset($claims['support_identity_id'])) {
            if (!is_int($claims['support_rev_epoch'] ?? null) || $claims['support_rev_epoch'] < 1) {
                throw self::invalid();
            }
            $epochs['rev:global:'.$claims['support_identity_id']] = $claims['support_rev_epoch'];
        }
        $this->proof->verify($epochs);

        return $claims;
    }

    private static function invalid(): DomainProblem
    {
        return IdentityProblems::forCode('invalid_assertion', 401);
    }
}
