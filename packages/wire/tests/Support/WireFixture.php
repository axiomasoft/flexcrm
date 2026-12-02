<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Support;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\NonceReplayStoreInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use LogicException;

final class WireFixture implements KeyRingInterface
{
    public const int NOW = 1_795_975_200_000;
    public const string PREFIX = 'AppWire';
    public const string CONTROL_CELL = 'cp';
    public const string CALLER_CELL = 'app-a';
    public const string TARGET_CELL = 'app-b';
    public const string PEER_CELL = 'app-c';
    /** @var non-empty-list<string> */
    public const array CELLS = [self::CONTROL_CELL, self::CALLER_CELL, self::TARGET_CELL, self::PEER_CELL];
    public const string ACCOUNT = '0194f3a0-0002-7000-8000-000000000003';
    public const string ACCOUNT_2 = '0194f3a0-0002-7000-8000-000000000023';
    public const string INCARNATION = '0194f3a0-0003-7000-8000-000000000004';
    public const string SCOPE = '0194f3a0-0005-7000-8000-000000000006';
    public const string ACTOR = '0194f3a0-0004-7000-8000-000000000005';
    public const string ROLE = '0194f3a0-0006-7000-8000-000000000007';
    public const string OPERATION_ID = '0194f3a1-1000-7000-8000-000000000101';
    public const string IDEMPOTENCY_KEY = 'at1:command-42';
    public const string TRACE = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    public function signingKey(string $issuerCell): WireKey
    {
        return $this->verificationKey($issuerCell, 'active') ?? throw new LogicException('Missing test key.');
    }

    public function verificationKey(string $issuerCell, string $kid): ?WireKey
    {
        return in_array($kid, ['active', 'retiring'], true)
            ? new WireKey($kid, hash('sha256', $issuerCell.'/'.$kid, true))
            : null;
    }

    public function headerConfig(string $cell = self::TARGET_CELL, string $signatureSuffix = 'Signature'): WireHeaderConfig
    {
        return new WireHeaderConfig(
            prefix: self::PREFIX,
            localCell: $cell,
            cells: self::CELLS,
            controlPlaneCell: self::CONTROL_CELL,
            signatureSuffix: $signatureSuffix,
        );
    }

    public function protocol(
        string $cell = self::TARGET_CELL,
        int $now = self::NOW,
        ?NonceReplayStoreInterface $nonceStore = null,
        bool $requireReadReplayProtection = true,
    ): WireProtocol {
        return new WireProtocol(
            $this->headerConfig($cell),
            $this,
            static fn (): int => $now,
            static fn (): int => 0,
            $nonceStore ?? ($requireReadReplayProtection ? new InMemoryRingNonceStore() : null),
            $requireReadReplayProtection,
        );
    }

    public static function operation(bool $mutation = true, bool $accountLevel = false, string $method = 'POST'): WireOperation
    {
        return new WireOperation('records.item.save', $method, '/internal/v1/records/items/save', $mutation, $accountLevel);
    }

    /** @return array<string, string|int|null> */
    public static function claims(): array
    {
        return [
            'account_id' => self::ACCOUNT,
            'incarnation' => self::INCARNATION,
            'scope_id' => self::SCOPE,
            'scope_mode' => 'scoped',
            'actor_id' => self::ACTOR,
            'active_role_id' => self::ROLE,
            'active_role_slug' => 'unit_operator',
            'role_revision' => 3,
            'policy_epoch' => 42,
            'access_epoch' => 17,
            'org_epoch' => 5,
            'issuer_cell' => self::CALLER_CELL,
            'audience_cell' => self::TARGET_CELL,
            'issued_at_unix_ms' => self::NOW,
            'nonce' => '0000000000000000',
            'hop_count' => 0,
        ];
    }

    /** @param array<string, string|int|null> $overrides */
    public function context(array $overrides = [], bool $accountLevel = false): WireContext
    {
        return WireContext::fromClaims(array_replace(self::claims(), $overrides), $this->headerConfig(), $accountLevel);
    }

    public function request(
        int $remaining = 500,
        string $body = '{"name":"Sample"}',
        ?WireContext $context = null,
        ?WireOperation $operation = null,
        string $kid = 'active',
    ): WireRequest {
        $context ??= $this->context();
        $operation ??= self::operation();
        $sender = $this->protocol($context->issuerCell, $context->issuedAtUnixMs);
        $request = $sender->request(
            $operation, $context, self::OPERATION_ID, $operation->mutation ? self::IDEMPOTENCY_KEY : null,
            $body, $remaining, self::TRACE,
        );
        if ($kid === 'active') {
            return $request;
        }

        return $this->resign($request, $kid, $context->issuerCell);
    }

    public function resign(WireRequest $request, string $kid, string $issuerCell = self::CALLER_CELL): WireRequest
    {
        $headers = $this->headerConfig($issuerCell);
        $key = $this->verificationKey($issuerCell, $kid) ?? throw new LogicException('Missing test key.');
        $idempotencyKey = $request->header($headers->idempotencyKey()) ?? $request->header('Idempotency-Key') ?? '';
        $signature = $key->mac(implode("\n", [
            'v1', $request->method, $request->path, $request->header($headers->context()) ?? '',
            $idempotencyKey, $request->header($headers->digest()) ?? '',
            $request->header($headers->deadline()) ?? '',
        ]));

        return self::header($request, $headers->signature(), 'v1;kid='.$kid.';sig='.$signature);
    }

    public static function header(WireRequest $request, string $header, ?string $value): WireRequest
    {
        $headers = $request->headers;
        if ($value === null) {
            unset($headers[$header]);
        } else {
            $headers[$header] = $value;
        }

        return new WireRequest($request->method, $request->path, $headers, $request->body);
    }

    public static function scope(WireCall $call): ScopeContext
    {
        $c = $call->context;
        $control = $c->audienceCell === self::CONTROL_CELL;

        return new ScopeContext(
            gucPrefix: 'wire_test',
            accountId: $c->accountId,
            incarnation: $c->incarnation,
            scopeId: $c->scopeId,
            scopeMode: $c->scopeMode,
            visibleScopeIds: $c->scopeId === null ? [] : [$c->scopeId],
            actorId: $c->actorId,
            activeRoleId: $c->activeRoleId,
            searchPath: SchemaSearchPath::from(['public']),
            activeRoleSlug: $c->activeRoleSlug,
            scopeGucNoun: 'scope',
            binding: $control ? null : new TenantBindingExpectation('pg:wire-test', $c->incarnation, 'test-generation'),
            verifyBinding: !$control,
        );
    }
}
