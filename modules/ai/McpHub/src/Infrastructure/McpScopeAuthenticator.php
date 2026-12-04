<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use FlexCrm\Modules\McpHub\Contracts\McpIdentity;
use FlexCrm\Modules\McpHub\Contracts\McpPrincipal;
use FlexCrm\Modules\McpHub\Contracts\McpToolConfirmation;
use InvalidArgumentException;
use JsonException;
use SodiumException;
use stdClass;

final readonly class McpScopeAuthenticator
{
    /** @param list<string> $origins @param array<string, string> $publicKeys */
    public function __construct(
        private JcsCanonicalizer $jcs,
        private string $issuer,
        private array $origins,
        private array $publicKeys,
    ) {}

    public function authenticate(?string $origin, ?string $authorization, string $audience, int $now): McpPrincipal
    {
        if ($origin === null || !in_array($origin, $this->origins, true)) {
            throw new McpFailure('origin_forbidden', 403, -32003);
        }
        try {
            if ($this->issuer === '' || !str_starts_with($audience, 'https://') || $authorization === null
                || strlen($authorization) > 32768
                || preg_match('/\ABearer ([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\z/i', $authorization, $parts) !== 1) {
                throw self::unauthorized();
            }
            [, $header, $payload, $signature] = $parts;
            $protected = $this->decode($header);
            $kid = $protected->kid ?? null;
            $key = is_string($kid) && $kid !== '' ? base64_decode($this->publicKeys[$kid] ?? '', true) : false;
            if (($protected->alg ?? null) !== 'EdDSA' || !is_string($protected->typ ?? null)
                || strcasecmp($protected->typ, 'at+jwt') !== 0
                || array_diff(array_keys(get_object_vars($protected)), ['alg', 'typ', 'kid']) !== []
                || $key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || !sodium_crypto_sign_verify_detached(self::base64Url($signature), $header.'.'.$payload, $key)) {
                throw self::unauthorized();
            }
            $claims = $this->decode($payload);
            if (($claims->iss ?? null) !== $this->issuer
                || !in_array($claims->aud ?? null, [$audience, [$audience]], true)
                || !is_int($claims->exp ?? null) || !is_int($claims->iat ?? null)
                || $claims->exp <= $now || $claims->iat < 0 || $claims->iat > $now
                || (property_exists($claims, 'nbf') && (!is_int($claims->nbf) || $claims->nbf > $now))) {
                throw self::unauthorized();
            }

            return $this->principal($claims, $now);
        } catch (WireError|InvalidArgumentException|JsonException|SodiumException) {
            throw self::unauthorized();
        }
    }

    private function principal(stdClass $claims, int $now): McpPrincipal
    {
        $kind = $claims->actor_kind ?? null;
        $run = $claims->delegation_run_id ?? null;
        $sub = $claims->sub ?? null;
        $delegated = property_exists($claims, 'act');
        if (!$this->uuid($sub) || !in_array($kind, ['user', 'agent', 'system'], true)
            || ($delegated && (!$claims->act instanceof stdClass || !$this->uuid($claims->act->sub ?? null)
                || $claims->act->sub === $sub || !$this->uuid($run) || $kind === 'user'
                || $claims->exp - $claims->iat > 900))
            || (!$delegated && ($kind !== 'user' || $run !== null))) {
            throw self::unauthorized();
        }

        $headers = new WireHeaderConfig('FlexCrm', 'ai', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central');
        $context = WireContext::fromClaims([
            'account_id' => $claims->account_id ?? null,
            $headers->scopeIdClaim => $claims->company_id ?? $claims->scope_id ?? null,
            $headers->scopeModeClaim => $claims->company_mode ?? $claims->scope_mode ?? null,
            'incarnation' => $claims->incarnation ?? null,
            'actor_id' => $sub,
            'active_role_id' => $claims->active_role_id ?? null,
            'active_role_slug' => $claims->active_role_slug ?? null,
            'role_revision' => $claims->role_revision ?? null,
            'policy_epoch' => $claims->policy_epoch ?? null,
            'access_epoch' => $claims->access_epoch ?? null,
            'org_epoch' => $claims->org_epoch ?? null,
            'issuer_cell' => 'ai',
            'audience_cell' => 'crm',
            'issued_at_unix_ms' => $now * 1000,
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => 0,
        ], $headers);
        if ($context->scopeMode->isSystem() || min($context->roleRevision, $context->accessEpoch, $context->orgEpoch) < 1) {
            throw self::unauthorized();
        }

        return new McpPrincipal(
            new McpIdentity(
                $context->accountId, $context->incarnation, (string) $context->scopeId, $context->scopeMode->value,
                $context->actorId, (string) $context->activeRoleId, (string) $context->activeRoleSlug,
                $context->roleRevision, $context->policyEpoch, $context->accessEpoch, $context->orgEpoch,
            ),
            $kind, $run,
            $this->claimList($claims->tariff_features ?? null),
            $this->claimList($claims->agent_capabilities ?? null),
            $this->claimList($claims->tool_allowlist ?? null),
            $this->claimList($claims->active_role_capabilities ?? null),
            $this->confirmation($claims, $delegated),
        );
    }

    private function confirmation(stdClass $claims, bool $delegated): ?McpToolConfirmation
    {
        if (!property_exists($claims, 'tool_confirmation')) {
            return null;
        }
        // The issuer may attest a same-subject human approval inside a short-lived access token.
        $proof = $claims->tool_confirmation;
        if ($delegated || $claims->exp - $claims->iat > 300 || !$proof instanceof stdClass
            || !is_string($proof->tool_name ?? null)
            || (preg_match('/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/', $proof->tool_name) !== 1
                && preg_match('/\A[a-z][a-z0-9]{1,15}\.[a-z][a-z0-9_]{2,47}\z/', $proof->tool_name) !== 1)
            || !is_string($proof->contract_hash ?? null) || preg_match('/\A(?:jcs-sha256-v1|sha-256):[a-f0-9]{64}\z/', $proof->contract_hash) !== 1
            || !is_string($proof->arguments_fingerprint ?? null) || preg_match('/\A(?:jcs-sha256-v1|sha-256):[a-f0-9]{64}\z/', $proof->arguments_fingerprint) !== 1
            || !is_string($proof->idempotency_key ?? null) || preg_match('/\Aat1:[A-Za-z0-9_-]{8,124}\z/', $proof->idempotency_key) !== 1) {
            throw self::unauthorized();
        }

        return new McpToolConfirmation(
            $proof->tool_name, $proof->contract_hash, $proof->arguments_fingerprint, $proof->idempotency_key,
            $claims->iat, $claims->exp,
        );
    }

    /** @return list<string> */
    private function claimList(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 256) {
            throw self::unauthorized();
        }
        foreach ($value as $claim) {
            if (!is_string($claim) || preg_match('/\A[a-z][a-z0-9_]*(?:[.:][a-z0-9_]+)*\z/', $claim) !== 1) {
                throw self::unauthorized();
            }
        }

        return $value;
    }

    private function decode(string $part): stdClass
    {
        $json = self::base64Url($part);
        $claims = json_decode($this->jcs->canonicalize($json, zeroFloat: true), flags: JSON_THROW_ON_ERROR);
        if (!$claims instanceof stdClass) {
            throw self::unauthorized();
        }

        return $claims;
    }

    private static function base64Url(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false || rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') !== $value) {
            throw self::unauthorized();
        }

        return $decoded;
    }

    private function uuid(mixed $value): bool
    {
        return is_string($value) && UuidV7::isValid($value);
    }

    private static function unauthorized(): McpFailure
    {
        return new McpFailure('invalid_access_token', 401, -32001);
    }
}
