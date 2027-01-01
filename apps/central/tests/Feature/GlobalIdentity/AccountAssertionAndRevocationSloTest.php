<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\GlobalIdentity;

use Flex\Kernel\Identifiers\UuidV7;
use Flex\Runtime\FileSecrets;
use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Identity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\Identity\Contracts\RevocationProof;
use FlexCrm\Modules\Identity\Contracts\SigningKeys;
use Flex\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use FlexCrm\Modules\Identity\Infrastructure\Ed25519TokenCodec;
use FlexCrm\Modules\Identity\Infrastructure\ImpersonationService;
use FlexCrm\Modules\Identity\Infrastructure\MountedSigningKeys;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/IdentityInvariantsH1H4Test.php';

final class AccountAssertionAndRevocationSloTest extends TestCase
{
    #[Group('identity-unit')]
    public function test_signed_assertion_expires_at_45_seconds_when_no_revocation_was_delivered(): void
    {
        $keys = $this->keys();
        $proof = $this->createMock(RevocationProof::class);
        $proof->expects(self::once())->method('verify')->with([
            'rev:global:0194f3a0-0004-7000-8000-000000000005' => 2,
            'rev:acc:0194f3a0-0002-7000-8000-000000000003:0194f3a0-0004-7000-8000-000000000005' => 3,
        ]);
        $assertions = new Ed25519AssertionIssuer(new Ed25519TokenCodec($keys, new JcsCanonicalizer(), 'https://id.flex1.ru'), $proof);
        $alpha = '0194f3a0-0002-7000-8000-000000000003';
        $identity = '0194f3a0-0004-7000-8000-000000000005';
        $jwt = $assertions->issue($assertions->prepare(), $identity, $alpha, 2, 3, 4, 1000);
        $verified = $assertions->verify($jwt, $alpha, 1044);
        self::assertSame($identity, $verified['sub']);
        self::assertSame(1045, $verified['exp']);
        self::assertSame(4, $verified['pol_epoch']);
        $this->assertProblem('identity.invalid_assertion', 401, fn () => $assertions->verify($jwt, $alpha, 1045));
    }

    #[Group('identity-unit')]
    public function test_wrong_audience_tampered_signature_unknown_kid_and_duplicate_json_are_rejected(): void
    {
        $proof = $this->createMock(RevocationProof::class);
        $proof->expects(self::never())->method('verify');
        $assertions = new Ed25519AssertionIssuer(new Ed25519TokenCodec($this->keys(), new JcsCanonicalizer(), 'https://id.flex1.ru'), $proof);
        $alpha = UuidV7::generate();
        $identity = UuidV7::generate();
        $key = $assertions->prepare();
        $jwt = $assertions->issue($key, $identity, $alpha, 2, 3, 4, 1000);
        $this->assertProblem('identity.invalid_assertion', 401, fn () => $assertions->verify($jwt, UuidV7::generate(), 1000));
        [$head, $body, $sig] = explode('.', $jwt);
        $tampered = $head.'.'.$body.'.'.($sig[0] === 'A' ? 'B' : 'A').substr($sig, 1);
        $this->assertProblem('identity.invalid_assertion', 401, fn () => $assertions->verify($tampered, $alpha, 1000));

        $unknown = $assertions->issue(['kid' => 'unknown'] + $key, $identity, $alpha, 2, 3, 4, 1000);
        $this->assertProblem('identity.invalid_assertion', 401, fn () => $assertions->verify($unknown, $alpha, 1000));

        $duplicate = rtrim(strtr(base64_encode('{"iss":"https://id.flex1.ru","exp":1045,"exp":1046}'), '+/', '-_'), '=');
        $signed = $head.'.'.$duplicate;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached($signed, $key['key']), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $this->assertProblem('identity.invalid_assertion', 401, fn () => $assertions->verify($signed.'.'.$signature, $alpha, 1000));

        $noncanonical = sodium_bin2base64(' '.sodium_base642bin($body, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $signed = $head.'.'.$noncanonical;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached($signed, $key['key']), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $this->assertProblem('identity.invalid_assertion', 401, fn () => $assertions->verify($signed.'.'.$signature, $alpha, 1000));
    }

    #[Group('identity-unit')]
    public function test_assertion_accepts_a_pat_with_the_full_supported_ability_list(): void
    {
        $proof = $this->createMock(RevocationProof::class);
        $proof->expects(self::once())->method('verify');
        $assertions = new Ed25519AssertionIssuer(new Ed25519TokenCodec($this->keys(), new JcsCanonicalizer(), 'https://id.flex1.ru'), $proof);
        $account = UuidV7::generate();
        $abilities = array_map(static fn (int $n): string => str_pad('ability.'.$n, 128, 'x'), range(1, 64));
        $jwt = $assertions->issue($assertions->prepare(), UuidV7::generate(), $account, 1, 1, 1, 1000, [
            'pat_id' => UuidV7::generate(), 'active_role_id' => UuidV7::generate(), 'company_id' => UuidV7::generate(),
            'abilities' => $abilities,
        ]);
        self::assertSame($abilities, $assertions->verify($jwt, $account, 1001)['abilities']);
    }

    #[Group('identity-unit')]
    public function test_pat_proof_uses_token_epoch_and_fails_closed_when_offline(): void
    {
        $alpha = UuidV7::generate();
        $identity = UuidV7::generate();
        $pat = UuidV7::generate();
        $proof = $this->createMock(RevocationProof::class);
        $proof->expects(self::once())->method('verify')->with([
            'rev:global:'.$identity => 1, 'rev:acc:'.$alpha.':'.$identity => 1, 'rev:pat:'.$pat => 0,
        ])->willThrowException(IdentityProblems::proofUnavailable());
        $assertions = new Ed25519AssertionIssuer(new Ed25519TokenCodec($this->keys(), new JcsCanonicalizer(), 'https://id.flex1.ru'), $proof);
        $jwt = $assertions->issue($assertions->prepare(), $identity, $alpha, 1, 1, 1, 1000, [
            'pat_id' => $pat, 'active_role_id' => UuidV7::generate(), 'company_id' => UuidV7::generate(), 'abilities' => ['identity.me'],
        ]);
        $this->assertProblem('identity.proof_unavailable', 503, fn () => $assertions->verify($jwt, $alpha, 1020));
    }

    #[Group('identity-unit')]
    public function test_mounted_key_rotation_keeps_pre_rotation_assertions_verifiable(): void
    {
        $directory = sys_get_temp_dir().'/flexcrm-idp-keys-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $rotate = static function (string $file, array $ring) use ($directory): void {
            $temp = $directory.'/next.json';
            file_put_contents($temp, json_encode($ring, JSON_THROW_ON_ERROR));
            self::assertTrue(rename($temp, $directory.'/'.$file));
        };
        try {
            $seeds = ['first' => random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES), 'second' => random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES)];
            $public = array_map(static fn (string $seed): string => base64_encode(
                sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)),
            ), $seeds);
            $rotate('verification.json', ['keys' => $public]);
            $rotate('signing.json', ['active' => 'first', 'keys' => array_map(base64_encode(...), $seeds)]);
            $proof = $this->createMock(RevocationProof::class);
            $proof->expects(self::exactly(2))->method('verify');
            $keys = new MountedSigningKeys(new FileSecrets($directory));
            $issuer = new Ed25519AssertionIssuer(new Ed25519TokenCodec($keys, new JcsCanonicalizer(), 'https://id.flex1.ru'), $proof);
            $actor = UuidV7::generate();
            $account = UuidV7::generate();
            $first = $issuer->prepare();
            self::assertSame('first', $first['kid']);
            $before = $issuer->issue($first, $actor, $account, 1, 1, 1, 1000);
            $rotate('signing.json', ['active' => 'second', 'keys' => array_map(base64_encode(...), $seeds)]);
            $second = $issuer->prepare();
            self::assertSame('second', $second['kid']);
            $after = $issuer->issue($second, $actor, $account, 1, 1, 1, 1005);
            self::assertSame($actor, $issuer->verify($before, $account, 1010)['sub']);
            self::assertSame($actor, $issuer->verify($after, $account, 1010)['sub']);
        } finally {
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    #[Group('identity-integration')]
    public function test_impersonation_requires_two_actors_and_a_four_hour_grant(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $support = $fixture->identity('support@example.test');
            $approver = $fixture->identity('approver@example.test');
            $target = $fixture->identity();
            $account = $fixture->account($target, 'alpha')['account'];
            $service = $fixture->app->make(ImpersonationService::class);
            $this->assertProblem('identity.invalid_impersonation_grant', 422,
                fn () => $service->grant($support, $support, $target, $account, 'T1', 'support', 1800));
            $this->assertProblem('identity.invalid_impersonation_grant', 422,
                fn () => $service->grant($support, $approver, $target, $account, 'T1', 'support', 14401));
            $grant = $service->grant($support, $approver, $target, $account, 'T1', 'support', 14400);
            $this->assertProblem('identity.invalid_impersonation_grant', 403, fn () => $service->mint($grant, $target));
            $claims = $fixture->app->make(Ed25519AssertionIssuer::class)->verify($service->mint($grant, $support), $account, now()->timestamp);
            self::assertSame($target, $claims['sub']);
            self::assertSame($target, $claims['target_identity_id']);
            self::assertSame($support, $claims['support_identity_id']);
            self::assertSame($grant, $claims['impersonation_grant_id']);
        });
    }

    #[Group('identity-integration')]
    public function test_switching_accounts_and_signed_membership_revocation_are_account_local(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $id = $fixture->identity();
            $admin = $fixture->identity('admin@example.test');
            $alpha = $fixture->account($id, 'alpha');
            $beta = $fixture->account($id, 'beta');
            $fixture->db->table('identity.cp_identity_accounts')->insert([
                'identity_id' => $admin, 'account_id' => $alpha['account'], 'last_company_id' => $alpha['company'],
            ]);
            self::assertSame($id, $fixture->login()['identity_id']);
            $first = $fixture->call('POST', '/api/v1/auth/switch-account', ['account_id' => $alpha['account']],
                ['Idempotency-Key' => 'alpha']);
            $second = $fixture->call('POST', '/api/v1/auth/switch-account', ['account_id' => $beta['account']],
                ['Idempotency-Key' => 'beta']);
            self::assertSame(200, $first->getStatusCode());
            self::assertSame(200, $second->getStatusCode());
            $alphaJwt = $fixture->body($first)['assertion'];
            $betaJwt = $fixture->body($second)['assertion'];
            $assertions = $fixture->app->make(Ed25519AssertionIssuer::class);
            self::assertSame($id, $assertions->verify($alphaJwt, $alpha['account'], now()->timestamp)['sub']);
            self::assertSame($id, $assertions->verify($betaJwt, $beta['account'], now()->timestamp)['sub']);

            $role = UuidV7::generate();
            $payload = ['account_id' => $alpha['account'], 'identity_id' => $id,
                'reason' => 'member_removed', 'revoked_by_identity_id' => $admin];
            $wire = $fixture->wire('revoke-membership', $alpha, $admin, $role, $payload, 'remove-accountant');
            self::assertSame(200, $wire->getStatusCode(), $wire->getContent());
            $retry = $fixture->wire('revoke-membership', $alpha, $admin, $role, $payload, 'remove-accountant');
            self::assertSame(200, $retry->getStatusCode());
            self::assertTrue($fixture->body($retry)['replayed']);
            self::assertSame(2, $fixture->body($retry)['data']['revocation_epoch']);
            self::assertSame(0, $fixture->db->table('identity.cp_identities_wire_commands')->count());
            $fixture->db->transaction(static function (Connection $db) use ($alpha, $beta): void {
                $db->selectOne("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$beta['account']]);
                self::assertSame(0, $db->table('identity.cp_identities_wire_commands')->count());
                $db->selectOne("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$alpha['account']]);
                self::assertSame(1, $db->table('identity.cp_identities_wire_commands')->count());
            });
            $this->assertProblem('identity.revoked', 401, fn () => $assertions->verify($alphaJwt, $alpha['account'], now()->timestamp));
            self::assertSame($id, $assertions->verify($betaJwt, $beta['account'], now()->timestamp)['sub']);
            $denied = $fixture->call('POST', '/api/v1/auth/switch-account', ['account_id' => $alpha['account']],
                ['Idempotency-Key' => 'alpha-after-revocation']);
            self::assertSame(403, $denied->getStatusCode());
            self::assertSame('membership_revoked', $fixture->body($denied)['error_code']);
        });
    }

    private function assertProblem(string $code, int $status, callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected an identity problem.');
        } catch (DomainProblem $error) {
            self::assertSame($code, $error->errorCode);
            self::assertSame($status, $error->httpStatus());
        }
    }

    private function keys(): SigningKeys
    {
        return new class implements SigningKeys {
            private readonly string $seed;
            private readonly string $public;

            public function __construct()
            {
                $this->seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
                $this->public = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($this->seed));
            }

            public function signingKey(): array
            {
                return ['kid' => 'current', 'key' => $this->seed];
            }

            public function publicKey(string $kid): ?string
            {
                return $kid === 'current' ? $this->public : null;
            }
        };
    }
}
