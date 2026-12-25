<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\SiblingF1ReadOnlyGatewayGuard;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\Ed25519SiblingTokenIssuer;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\ParitoneSiblingConfirmationV1;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ParitoneSiblingV1AndZ260Test extends TestCase
{
    private const int NOW = 1_800_000_000;
    private const string ACCOUNT_ID = '01963a80-7c10-7000-8000-112233445566';
    private const string COMPANY_ID = '01963a80-7c10-7000-8000-aabbccddeeff';
    private const string SUBJECT_ID = '01963a80-7c10-7000-8000-998877665544';
    private const string LOCAL_TENANT = 'ten_01J00000000000000000000001';
    private const string LOCAL_ORG = 'org_01J00000000000000000000001';
    private const string LOCAL_USER = 'usr_01J00000000000000000000001';
    private const string DEAL_UUID = '01963a80-7c10-7000-8000-0000000000da';
    private const string ROLE_ID = 'role_chief_accountant';
    private const string ORIGIN = 'https://crm.example.test';
    private const string CSRF = 'csrf-token-z260-valid';

    #[Test]
    public function matchesParitoneV1SpecConstants(): void
    {
        $specPath = dirname(__DIR__, 6).'/packages/paritone/spec/v1/sibling-auth.v1.json';
        if (! is_file($specPath)) {
            self::markTestSkipped('Sibling checkout packages/paritone/spec/v1/sibling-auth.v1.json not present.');
        }

        $raw = file_get_contents($specPath);
        self::assertIsString($raw);
        /** @var array<string, mixed> $spec */
        $spec = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);

        self::assertSame($spec['spec'], ParitoneSiblingConfirmationV1::SPEC_ID);
        self::assertSame($spec['header']['canonical'], ParitoneSiblingConfirmationV1::CANONICAL_HEADER);
        self::assertContains(ParitoneSiblingConfirmationV1::TRANSITION_ALIAS_HEADER, $spec['header']['transition_aliases']);
        self::assertSame($spec['jws']['alg'], ParitoneSiblingConfirmationV1::ALG);
        self::assertSame($spec['jws']['crv'], ParitoneSiblingConfirmationV1::CRV);
        self::assertSame($spec['jws']['typ'], ParitoneSiblingConfirmationV1::TYP);
        self::assertSame($spec['jws']['required_header_fields'], ParitoneSiblingConfirmationV1::REQUIRED_HEADER_FIELDS);
        self::assertSame($spec['limits']['max_token_ttl_sec'], ParitoneSiblingConfirmationV1::MAX_TOKEN_TTL_SEC);
        self::assertSame($spec['limits']['clock_skew_sec'], ParitoneSiblingConfirmationV1::CLOCK_SKEW_SEC);
        self::assertSame($spec['limits']['jti_retention_sec'], ParitoneSiblingConfirmationV1::JTI_RETENTION_SEC);
        self::assertSame($spec['actor_kinds'], ParitoneSiblingConfirmationV1::ACTOR_KINDS);
    }

    #[Test]
    public function headerExtractionAcceptsCanonicalOrAliasAndRejectsConflicts(): void
    {
        self::assertNull(ParitoneSiblingConfirmationV1::extractTokenHeader(['Accept' => 'application/json']));
        self::assertSame('tok-a', ParitoneSiblingConfirmationV1::extractTokenHeader([
            'X-Axioma-Sibling-Token' => 'tok-a',
        ]));
        self::assertSame('tok-b', ParitoneSiblingConfirmationV1::extractTokenHeader([
            'X-Sibling-Token' => 'tok-b',
        ]));
        self::assertSame('tok-same', ParitoneSiblingConfirmationV1::extractTokenHeader([
            'X-Axioma-Sibling-Token' => 'tok-same',
            'X-Sibling-Token' => 'tok-same',
        ]));

        try {
            $_ = ParitoneSiblingConfirmationV1::extractTokenHeader([
                'X-Axioma-Sibling-Token' => 'tok-a',
                'X-Sibling-Token' => 'tok-b',
            ]);
            self::fail('Expected conflicting canonical and alias headers to fail closed with 401.');
        } catch (DomainProblem $e) {
            self::assertSame(401, $e->httpStatus());
            self::assertSame('axioma.auth.unauthenticated', $e->context['wire_code'] ?? null);
        }
    }

    #[Test]
    public function matchesRustSiblingAdmissionAndSignedLaunchParityVectors(): void
    {
        $codec = new ParitoneSiblingConfirmationV1();
        $oldSeed = str_repeat(chr(7), 32);
        $newSeed = str_repeat(chr(8), 32);
        $oldPub = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($oldSeed));
        $newPub = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($newSeed));
        $keys = ['old' => $oldPub, 'new' => $newPub];

        // 1. Exact parity matrix from aifina/crates/aifina-api/tests/sibling_admission.rs
        /** @var array<string, array{bool, array<string, mixed>, int, string}> $matrix */
        $matrix = [
            'ext_no_epoch' => [false, [], 200, ''],
            'ext_aifina_exact_42' => [false, ['aifina_policy_epoch' => 42], 200, ''],
            'ext_target_exact_42' => [false, ['target_policy_epoch' => 42], 200, ''],
            'ext_aifina_min_42' => [false, ['aifina_epoch_min' => 42], 200, ''],
            'ext_target_min_41' => [false, ['target_epoch_min' => 41], 200, ''],
            'local_aifina_exact_42' => [true, ['aifina_policy_epoch' => 42], 200, ''],
            'local_target_exact_41_stale' => [true, ['target_policy_epoch' => 41], 409, 'axioma.auth.policy_epoch_stale'],
            'local_target_min_42_invalid' => [true, ['target_epoch_min' => 42], 401, 'axioma.auth.unauthenticated'],
            'local_no_epoch_invalid' => [true, [], 401, 'axioma.auth.unauthenticated'],
            'ext_aifina_exact_43_stale' => [false, ['aifina_policy_epoch' => 43], 409, 'axioma.auth.policy_epoch_stale'],
            'ext_target_min_43_stale' => [false, ['target_epoch_min' => 43], 409, 'axioma.auth.policy_epoch_stale'],
            'both_aifina_exact_and_target_min' => [false, ['aifina_policy_epoch' => 42, 'target_epoch_min' => 41], 401, 'axioma.auth.unauthenticated'],
            'both_target_exact_and_aifina_min' => [false, ['target_policy_epoch' => 42, 'aifina_epoch_min' => 41], 401, 'axioma.auth.unauthenticated'],
            'dup_exact_aliases' => [false, ['target_policy_epoch' => 42, 'aifina_policy_epoch' => 42], 401, 'axioma.auth.unauthenticated'],
            'dup_min_aliases' => [false, ['aifina_epoch_min' => 41, 'target_epoch_min' => 43], 401, 'axioma.auth.unauthenticated'],
            'null_target_epoch' => [false, ['target_policy_epoch' => null], 401, 'axioma.auth.unauthenticated'],
            'string_aifina_min' => [false, ['aifina_epoch_min' => '42'], 401, 'axioma.auth.unauthenticated'],
            'ext_with_local_subject_ulid' => [false, ['subject_id' => self::LOCAL_USER], 401, 'axioma.auth.unauthenticated'],
            'wrong_issuer' => [false, ['iss' => 'urn:other'], 401, 'axioma.auth.unauthenticated'],
            'wrong_audience' => [false, ['aud' => 'urn:other'], 401, 'axioma.auth.unauthenticated'],
            'blank_active_role' => [false, ['active_role_id' => '   '], 403, 'axioma.auth.permission_denied'],
            'unknown_actor_kind' => [false, ['actor_kind' => 'robot'], 401, 'axioma.auth.unauthenticated'],
            'dup_sibling_epoch_alias' => [false, ['crm_policy_epoch' => 19], 401, 'axioma.auth.unauthenticated'],
        ];

        foreach ($matrix as $name => [$legacy, $overrides, $expectedStatus, $expectedCode]) {
            $claims = $this->baseClaims('vec-'.$name, self::NOW);
            if ($legacy) {
                $claims['account_id'] = self::LOCAL_TENANT;
                $claims['company_id'] = self::LOCAL_ORG;
                $claims['subject_id'] = self::LOCAL_USER;
            }
            foreach ($overrides as $k => $v) {
                $claims[$k] = $v;
            }
            $token = $codec->sign($oldSeed, 'old', $claims);

            try {
                $verified = $codec->verify($token, $keys, self::NOW);
                ParitoneSiblingConfirmationV1::checkPolicyEpoch($verified, 42);
                self::assertSame(200, $expectedStatus, sprintf('Vector "%s" should have failed with %d %s.', $name, $expectedStatus, $expectedCode));
            } catch (DomainProblem $e) {
                self::assertSame($expectedStatus, $e->httpStatus(), sprintf('Vector "%s" status mismatch (%s).', $name, $e->errorCode));
                self::assertSame($expectedCode, $e->context['wire_code'] ?? null, sprintf('Vector "%s" wire code mismatch.', $name));
            }
        }

        // 2. Clock & TTL boundaries: exact parity with signature_and_clock_boundaries_precede_grants
        $clockCases = [
            [1, -6, 401],
            [1, -5, 200],
            [1, 6, 200],
            [1, 7, 401],
            [45, -6, 401],
            [45, -5, 200],
            [45, 50, 200],
            [45, 51, 401],
            [0, 0, 401],
            [46, 0, 401],
        ];
        foreach ($clockCases as [$ttl, $age, $expectedStatus]) {
            $claims = $this->baseClaims(sprintf('clock-%d-%d', $ttl, $age), self::NOW - $age);
            $claims['exp'] = (self::NOW - $age) + $ttl;
            $token = $codec->sign($newSeed, 'new', $claims);
            try {
                $_ = $codec->verify($token, $keys, self::NOW);
                self::assertSame(200, $expectedStatus, sprintf('Clock case ttl=%d age=%d unexpectedly passed.', $ttl, $age));
            } catch (DomainProblem $e) {
                self::assertSame($expectedStatus, $e->httpStatus(), sprintf('Clock case ttl=%d age=%d status mismatch.', $ttl, $age));
                self::assertSame('axioma.auth.unauthenticated', $e->context['wire_code'] ?? null);
            }
        }

        // 3. Key rotation: unknown kid & mismatched old kid signed with new seed
        foreach ([['unknown', $newSeed], ['old', $newSeed]] as [$kid, $seed]) {
            $claims = $this->baseClaims('key-'.$kid, self::NOW);
            $claims['target_epoch_min'] = 43;
            $token = $codec->sign($seed, $kid, $claims);
            try {
                $_ = $codec->verify($token, $keys, self::NOW);
                self::fail(sprintf('Expected key case "%s" to fail with 401 before epoch check.', $kid));
            } catch (DomainProblem $e) {
                self::assertSame(401, $e->httpStatus());
                self::assertSame('axioma.auth.unauthenticated', $e->context['wire_code'] ?? null);
            }
        }

        // 4. Legacy FlexCRM profile (crm_policy_epoch + target_policy_epoch + urn:axioma:flexcrm)
        $legacyClaims = $this->baseClaims('legacy-profile', self::NOW);
        unset($legacyClaims['sibling_policy_epoch']);
        $legacyClaims['iss'] = 'urn:axioma:flexcrm';
        $legacyClaims['crm_policy_epoch'] = 17;
        $legacyClaims['target_policy_epoch'] = 42;
        $legacyToken = $codec->sign($oldSeed, 'old', $legacyClaims);

        try {
            $_ = $codec->verify($legacyToken, $keys, self::NOW);
            self::fail('Default issuer policy must reject urn:axioma:flexcrm.');
        } catch (DomainProblem $e) {
            self::assertSame(401, $e->httpStatus());
            self::assertSame('axioma.auth.unauthenticated', $e->context['wire_code'] ?? null);
        }

        $verifiedLegacy = $codec->verify($legacyToken, $keys, self::NOW, ['urn:axioma:flexcrm']);
        self::assertSame(17, $verifiedLegacy['sibling_policy_epoch']);
        self::assertSame(42, $verifiedLegacy['exact_policy_epoch']);
        ParitoneSiblingConfirmationV1::checkPolicyEpoch($verifiedLegacy, 42);
        try {
            ParitoneSiblingConfirmationV1::checkPolicyEpoch($verifiedLegacy, 43);
            self::fail('Expected stale policy epoch 409 on c4/p7 mismatch.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('axioma.auth.policy_epoch_stale', $e->context['wire_code'] ?? null);
            self::assertSame(43, $e->context['current_epoch'] ?? null);
        }
    }

    #[Test]
    public function crossMethodJtiReplayNonCanonicalJsonAndLaunchTypeRejection(): void
    {
        $codec = new ParitoneSiblingConfirmationV1();
        $seed = str_repeat(chr(7), 32);
        $pub = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed));
        $keys = ['old' => $pub];

        // 1. Cross-method replay protection: GET list succeeds, same jti on GET current / POST grid-window / POST mcp fails 401
        $replayStore = [];
        $nowMs = self::NOW * 1000;
        ParitoneSiblingConfirmationV1::consumeJtiSingleUse(
            $replayStore,
            'jti-cross-method-1',
            $nowMs,
            'GET',
            '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices',
        );
        foreach ([
            ['GET', '/api/v1/org/current'],
            ['POST', '/api/v1/seams/sibling/invoice/grid-window'],
            ['POST', '/mcp/v1'],
            ['POST', '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices'],
        ] as [$method, $path]) {
            try {
                ParitoneSiblingConfirmationV1::consumeJtiSingleUse($replayStore, 'jti-cross-method-1', $nowMs + 1000, $method, $path);
                self::fail(sprintf('Expected cross-method replay on %s %s to fail closed.', $method, $path));
            } catch (DomainProblem $e) {
                self::assertSame(401, $e->httpStatus());
                self::assertSame('axioma.auth.sibling_token_replayed', $e->context['wire_code'] ?? null);
            }
        }
        self::assertCount(1, $replayStore);

        // 2. Non-canonical JCS payload (whitespace/unsorted keys) rejected for external UUIDv7
        $jcs = new JcsCanonicalizer();
        $headerB64 = rtrim(strtr(base64_encode($jcs->canonicalizeValue([
            'alg' => 'EdDSA',
            'crv' => 'Ed25519',
            'kid' => 'old',
            'typ' => 'axioma.sibling+jwt',
        ], true)), '+/', '-_'), '=');
        $unsortedPayload = json_encode($this->baseClaims('noncanon', self::NOW), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $payloadB64 = rtrim(strtr(base64_encode($unsortedPayload), '+/', '-_'), '=');
        $sigInput = $headerB64.'.'.$payloadB64;
        $sig = sodium_crypto_sign_detached($sigInput, sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed)));
        $nonCanonToken = $sigInput.'.'.rtrim(strtr(base64_encode($sig), '+/', '-_'), '=');
        try {
            $_ = $codec->verify($nonCanonToken, $keys, self::NOW);
            self::fail('Expected non-canonical JSON payload to fail closed with 401.');
        } catch (DomainProblem $e) {
            self::assertSame(401, $e->httpStatus());
            self::assertSame('axioma.auth.unauthenticated', $e->context['wire_code'] ?? null);
        }

        // 3. Message 1 launch token (typ=flexcrm.sibling.launch+jwt, no crv) rejected as Message 3
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting('old');
        $launchToken = $issuer->issueLaunchToken([
            'iss' => Ed25519SiblingTokenIssuer::ISSUER,
            'sub' => self::SUBJECT_ID,
            'aud' => 'https://aifina.internal.flex1.ru',
            'jti' => 'launch-as-msg3',
            'nonce' => 'nonce-1',
            'iat' => self::NOW,
            'exp' => self::NOW + 60,
        ]);
        $issuerPub = base64_decode($issuer->publicKeyBase64(), true);
        self::assertIsString($issuerPub);
        try {
            $_ = $codec->verify($launchToken, ['old' => $issuerPub], self::NOW);
            self::fail('Expected Message 1 launch_token to be rejected as Message 3.');
        } catch (DomainProblem $e) {
            self::assertSame(401, $e->httpStatus());
            self::assertSame('axioma.auth.unauthenticated', $e->context['wire_code'] ?? null);
        }

        // 4. Zero Token Passthrough rejected recursively
        $badClaims = $this->baseClaims('passthrough', self::NOW);
        $badClaims['nested'] = ['crm_session_token' => 'secret'];
        try {
            $_ = $codec->sign($seed, 'old', $badClaims);
            self::fail('Expected passthrough session token to be rejected.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('auth.session_token_passthrough_forbidden', $e->errorCode);
        }
    }

    #[Test]
    public function z260GatewayRejectsDisabledCsrfOriginFetchMetadataPostCreateAndMcp(): void
    {
        $forwardedCount = 0;
        $disabledGuard = new SiblingF1ReadOnlyGatewayGuard([self::ORIGIN]);
        self::assertFalse($disabledGuard->isEnabled());

        try {
            $_ = $disabledGuard->authorizeBeforeForward(
                'POST',
                '/api/v1/seams/sibling/invoice/grid-window',
                $this->validPostHeaders(),
                'sess-z260',
                self::CSRF,
            );
            self::fail('Expected disabled F1 gateway to fail closed with 503.');
        } catch (DomainProblem $e) {
            self::assertSame(503, $e->httpStatus());
            self::assertSame('sibling.f1_profile_disabled', $e->errorCode);
        }

        $guard = new SiblingF1ReadOnlyGatewayGuard([self::ORIGIN], enabled: true);

        // 1. Two allowed F1 reads through the gateway (window + preview), cookies & CSRF stripped outbound
        foreach ([
            ['POST', '/api/v1/seams/sibling/invoice/grid-window', 'f1.grid_window'],
            ['POST', '/api/v1/seams/sibling/invoice/form-preview', 'f1.form_preview'],
        ] as [$method, $path, $expectedOp]) {
            $res = $guard->authorizeBeforeForward($method, $path, $this->validPostHeaders(), 'sess-z260', self::CSRF);
            self::assertSame($expectedOp, $res['operation']);
            self::assertSame($method, $res['upstream_method']);
            self::assertSame($path, $res['upstream_path']);
            self::assertArrayNotHasKey('Cookie', $res['forwarded_headers']);
            self::assertArrayNotHasKey('X-CSRF-Token', $res['forwarded_headers']);
            self::assertArrayNotHasKey('Origin', $res['forwarded_headers']);
            self::assertArrayNotHasKey('Sec-Fetch-Site', $res['forwarded_headers']);
            ++$forwardedCount;
        }
        self::assertSame(2, $forwardedCount);

        // 2. GET allowed F1 reads (list, detail, screen, pdf)
        foreach ([
            ['/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices', 'f1.list_invoices'],
            ['/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices/doc_184', 'f1.get_invoice'],
            ['/api/v1/seams/sibling/screens/invoice', 'f1.screen_invoice'],
            ['/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices/doc_184/pdf', 'f1.invoice_pdf'],
        ] as [$path, $expectedOp]) {
            $res = $guard->authorizeBeforeForward('GET', $path, [
                'Origin' => self::ORIGIN,
                'Sec-Fetch-Site' => 'same-origin',
                'Cookie' => 'flexcrm_session=opaque',
            ], 'sess-z260', self::CSRF);
            self::assertSame($expectedOp, $res['operation']);
            self::assertArrayNotHasKey('Cookie', $res['forwarded_headers']);
        }

        // 3. Negative Z260 cases: every single one rejected BEFORE forwarding
        $deniedCases = [
            'missing_csrf' => ['POST', '/api/v1/seams/sibling/invoice/grid-window', ['Origin' => self::ORIGIN, 'Sec-Fetch-Site' => 'same-origin'], 'sess-z260', 403, 'sibling.csrf_invalid'],
            'wrong_csrf' => ['POST', '/api/v1/seams/sibling/invoice/grid-window', ['Origin' => self::ORIGIN, 'Sec-Fetch-Site' => 'same-origin', 'X-CSRF-Token' => 'wrong'], 'sess-z260', 403, 'sibling.csrf_invalid'],
            'foreign_origin' => ['POST', '/api/v1/seams/sibling/invoice/grid-window', ['Origin' => 'https://evil.example', 'Sec-Fetch-Site' => 'same-origin', 'X-CSRF-Token' => self::CSRF], 'sess-z260', 403, 'sibling.origin_forbidden'],
            'null_origin' => ['POST', '/api/v1/seams/sibling/invoice/grid-window', ['Origin' => 'null', 'Sec-Fetch-Site' => 'same-origin', 'X-CSRF-Token' => self::CSRF], 'sess-z260', 403, 'sibling.origin_forbidden'],
            'cross_site_fetch' => ['POST', '/api/v1/seams/sibling/invoice/grid-window', ['Origin' => self::ORIGIN, 'Sec-Fetch-Site' => 'cross-site', 'X-CSRF-Token' => self::CSRF], 'sess-z260', 403, 'sibling.fetch_metadata_denied'],
            'missing_fetch_site' => ['POST', '/api/v1/seams/sibling/invoice/grid-window', ['Origin' => self::ORIGIN, 'X-CSRF-Token' => self::CSRF], 'sess-z260', 403, 'sibling.fetch_metadata_denied'],
            'ordinary_sibling_post_org' => ['POST', '/api/v1/org/current', $this->validPostHeaders(), 'sess-z260', 403, 'sibling.f1_write_forbidden'],
            'ordinary_sibling_post_saga' => ['POST', '/api/v1/seams/sibling/sagas/step', $this->validPostHeaders(), 'sess-z260', 403, 'sibling.f1_write_forbidden'],
            'legacy_analytics_grid_post' => ['POST', '/api/v1/analytics/grid-window', $this->validPostHeaders(), 'sess-z260', 403, 'sibling.f1_write_forbidden'],
            'legacy_form_preview_edit_post' => ['POST', '/api/v1/ui/form-preview', $this->validPostHeaders(), 'sess-z260', 403, 'sibling.f1_write_forbidden'],
            'post_create_on_list_path' => ['POST', '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices', $this->validPostHeaders(), 'sess-z260', 403, 'sibling.f1_write_forbidden'],
            'mcp_post' => ['POST', '/mcp/v1', $this->validPostHeaders(), 'sess-z260', 403, 'sibling.f1_mcp_forbidden'],
            'mcp_get' => ['GET', '/mcp/v1', ['Origin' => self::ORIGIN, 'Sec-Fetch-Site' => 'same-origin'], 'sess-z260', 403, 'sibling.f1_mcp_forbidden'],
            'client_sibling_token_spoof' => ['POST', '/api/v1/seams/sibling/invoice/grid-window', [...$this->validPostHeaders(), 'X-Axioma-Sibling-Token' => 'forged'], 'sess-z260', 403, 'sibling.client_header_forbidden'],
            'client_legacy_alias_spoof' => ['POST', '/api/v1/seams/sibling/invoice/grid-window', [...$this->validPostHeaders(), 'X-Sibling-Token' => 'forged'], 'sess-z260', 403, 'sibling.client_header_forbidden'],
            'client_flex_header_spoof' => ['GET', '/api/v1/seams/sibling/screens/invoice', ['Origin' => self::ORIGIN, 'Sec-Fetch-Site' => 'same-origin', 'X-Flex-Sibling-Token' => 'forged'], 'sess-z260', 403, 'sibling.client_header_forbidden'],
            'path_traversal_bypass' => ['GET', '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices/../pdf', ['Origin' => self::ORIGIN, 'Sec-Fetch-Site' => 'same-origin'], 'sess-z260', 403, 'sibling.route_forbidden'],
            'encoded_slash_bypass' => ['GET', '/api/v1/seams/sibling/deals/'.self::DEAL_UUID.'/invoices%2f..', ['Origin' => self::ORIGIN, 'Sec-Fetch-Site' => 'same-origin'], 'sess-z260', 403, 'sibling.route_forbidden'],
            'expired_session' => ['POST', '/api/v1/seams/sibling/invoice/grid-window', $this->validPostHeaders(), null, 401, 'sibling.session_required'],
        ];

        foreach ($deniedCases as $name => [$method, $path, $headers, $sessionId, $expectedStatus, $expectedCode]) {
            try {
                $_ = $guard->authorizeBeforeForward($method, $path, $headers, $sessionId, self::CSRF);
                self::fail(sprintf('Z260 case "%s" unexpectedly allowed.', $name));
            } catch (DomainProblem $e) {
                self::assertSame($expectedStatus, $e->httpStatus(), sprintf('Z260 case "%s" status mismatch.', $name));
                self::assertSame($expectedCode, $e->errorCode, sprintf('Z260 case "%s" code mismatch.', $name));
            }
        }
        // Forwarding count unchanged across all 19 rejected cases
        $afterDeniedCount = $forwardedCount;
        self::assertSame(2, $afterDeniedCount);

        // 4. Reload after session restoration succeeds cleanly
        $restored = $guard->authorizeBeforeForward(
            'POST',
            '/api/v1/seams/sibling/invoice/grid-window',
            $this->validPostHeaders(),
            'sess-z260-restored',
            self::CSRF,
        );
        self::assertSame('f1.grid_window', $restored['operation']);
    }

    /**
     * @return array<string, mixed>
     */
    private function baseClaims(string $jti, int $iat): array
    {
        return [
            'iss' => 'urn:axioma:sibling',
            'aud' => 'urn:axioma:aifina',
            'jti' => $jti,
            'iat' => $iat,
            'exp' => $iat + 45,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'subject_id' => self::SUBJECT_ID,
            'active_role_id' => self::ROLE_ID,
            'actor_kind' => 'human',
            'sibling_policy_epoch' => 19,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function validPostHeaders(): array
    {
        return [
            'Origin' => self::ORIGIN,
            'Sec-Fetch-Site' => 'same-origin',
            'X-CSRF-Token' => self::CSRF,
            'Content-Type' => 'application/json',
            'Cookie' => 'flexcrm_session=opaque-session-marker',
        ];
    }
}
