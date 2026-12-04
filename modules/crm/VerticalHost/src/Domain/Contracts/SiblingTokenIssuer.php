<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Contracts;

/**
 * Cryptographic Ed25519 token issuer and verifier for 1st-party sibling SSO (`ADR-N24`, `CF-22`,
 * RFC 8707 Resource Indicators + RFC 8693 OBO `act` claim, strictly Zero Token Passthrough).
 */
interface SiblingTokenIssuer
{
    /**
     * Issues a single-use 60-second Ed25519 `launch_token`.
     *
     * @param array<string, mixed> $claims
     */
    #[\NoDiscard]
    public function issueLaunchToken(array $claims): string;

    /**
     * Verifies Ed25519 signature, expiration, and RFC 8707 audience of a `launch_token`.
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function verifyLaunchToken(string $token, string $expectedAudience, int $nowUnix): array;

    /**
     * Issues a 900-second Ed25519 RFC 8707 + RFC 8693 OBO `access_token`.
     *
     * @param array<string, mixed> $claims
     */
    #[\NoDiscard]
    public function issueOboAccessToken(array $claims): string;

    /**
     * Verifies Ed25519 signature, expiration, and RFC 8707 audience of an OBO `access_token`.
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function verifyOboAccessToken(string $token, string $expectedAudience, int $nowUnix): array;

    #[\NoDiscard]
    public function keyId(): string;

    #[\NoDiscard]
    public function publicKeyBase64(): string;
}
