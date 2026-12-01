<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Security;

use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Wire\Signing\WireContext;
use FlexCrm\Modules\AgentRuntime\Application\Services\ArgumentsFingerprint;
use FlexCrm\Modules\AgentRuntime\Contracts\{RuntimeFailure, RuntimePrincipal};
use FlexCrm\Modules\AgentRuntime\Domain\{ApprovalProof, ConfirmationChannel};
use stdClass;

final readonly class SignedApprovalAuthenticator
{
    /** @param array<string, mixed> $config */
    public function __construct(private ArgumentsFingerprint $json, private array $config) {}

    public function authenticate(string $previewId, #[\SensitiveParameter] ?string $bearer, int $now): ApprovalProof
    {
        if ($bearer === null || strlen($bearer) > 8192 || !preg_match(
            '/\ABearer ([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\z/i', $bearer, $parts,
        )) {
            throw $this->denied();
        }
        try {
            $header = $this->json->parse($this->decode($parts[1]));
            $signature = $this->decode($parts[3]);
            $kid = $header->kid ?? null;
            $keys = $this->config['keys'];
            $key = is_string($kid) && is_string($keys[$kid] ?? null) ? base64_decode($keys[$kid], true) : false;
            if (($header->alg ?? null) !== 'EdDSA' || ($header->typ ?? null) !== 'flexcrm-approval+jwt'
                || count(get_object_vars($header)) !== 3 || $key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
                || !sodium_crypto_sign_verify_detached($signature, $parts[1].'.'.$parts[2], $key)) {
                throw $this->denied();
            }
            $claims = $this->json->parse($this->decode($parts[2]));
        } catch (RuntimeFailure|\SodiumException) {
            throw $this->denied();
        }
        $issuer = $this->config['issuer'];
        $audience = $this->config['audience'];
        if ($issuer === '' || $audience === '' || ($claims->iss ?? null) !== $issuer || ($claims->aud ?? null) !== $audience
            || ($claims->preview_id ?? null) !== $previewId || ($claims->actor_type ?? null) !== 'human'
            || !is_int($claims->iat ?? null) || !is_int($claims->exp ?? null) || $claims->iat < $now - 300
            || $claims->iat > $now || $claims->exp <= $now || $claims->exp - $claims->iat > 300
            || !is_int($claims->policy_epoch ?? null) || $claims->policy_epoch < 0
            || !is_int($claims->tariff_epoch ?? null) || $claims->tariff_epoch < 0
            || !is_string($claims->channel ?? null) || !is_string($claims->idempotency_key ?? null)
            || !is_string($claims->args_fingerprint ?? null) || !preg_match('/\Asha-256:[a-f0-9]{64}\z/', $claims->args_fingerprint)
            || (property_exists($claims, 'nbf') && (!is_int($claims->nbf) || $claims->nbf > $now))) {
            throw $this->denied();
        }

        return new ApprovalProof($this->principal($claims),
            new ConfirmationChannel($claims->channel, $this->config['allowed_channels']),
            hash('sha256', $parts[1].'.'.$parts[2].'.'.$parts[3]), $claims->idempotency_key, $claims->args_fingerprint);
    }

    private function principal(stdClass $claims): RuntimePrincipal
    {
        foreach (['account_id', 'company_id', 'sub', 'active_role_id'] as $name) {
            if (!is_string($claims->{$name} ?? null) || !preg_match(WireContext::UUID_V7, $claims->{$name})) {
                throw $this->denied();
            }
        }
        $tenant = $this->config['tenant'];
        if ($tenant['account_id'] !== $claims->account_id || !is_string($claims->incarnation ?? null)
            || $tenant['incarnation'] !== $claims->incarnation || !is_string($tenant['resource_ref'])
            || !is_string($tenant['recovery_generation']) || !is_string($claims->active_role_slug ?? null)
            || !preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $claims->active_role_slug)) {
            throw $this->denied();
        }

        return new RuntimePrincipal(new ScopeContext(
            'flexcrm', $claims->account_id, $claims->incarnation, $claims->company_id, ScopeMode::Scoped,
            [$claims->company_id], $claims->sub, $claims->active_role_id, SchemaSearchPath::from(['ai','ai_agt','pg_temp']),
            activeRoleSlug: $claims->active_role_slug, scopeGucNoun: 'company',
            binding: new TenantBindingExpectation($tenant['resource_ref'], $claims->incarnation, $tenant['recovery_generation']),
        ), $claims->policy_epoch, $claims->tariff_epoch);
    }

    private function decode(#[\SensitiveParameter] string $text): string
    {
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);
        if ($bytes === false || rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=') !== $text) {
            throw $this->denied();
        }

        return $bytes;
    }

    private function denied(): RuntimeFailure
    {
        return new RuntimeFailure(401, 'invalid_approval_proof');
    }
}
