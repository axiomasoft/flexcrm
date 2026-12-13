<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Unit;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException as KernelDuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer as KernelJcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest as KernelJcsDigest;
use FlexChassis\Kernel\Json\JsonObject as KernelJsonObject;
use FlexChassis\Kernel\Json\StreamingJsonLexer as KernelStreamingJsonLexer;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Jcs\DuplicateJsonKeyException;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Jcs\JsonObject;
use FlexChassis\Wire\Jcs\StreamingJsonLexer;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireContextHeader;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\WireProtocol;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class WireHeaderConfigAndContextS17Test extends TestCase
{
    public function testPublicContextUuidPatternUsesTheKernelValidator(): void
    {
        self::assertSame(UuidV7::PATTERN, WireContext::UUID_V7);
        self::assertSame(1, preg_match(WireContext::UUID_V7, F::ACCOUNT));
        self::assertSame(0, preg_match(WireContext::UUID_V7, F::ACCOUNT."\n"));
    }

    public function testScopedAndAccountLevelClaimsRoundTrip(): void
    {
        $context = WireContext::fromClaims(F::claims(), (new F())->headerConfig());

        self::assertSame(F::SCOPE, $context->scopeId);
        self::assertSame(ScopeMode::Scoped, $context->scopeMode);
        self::assertFalse($context->scopeMode->isSystem());
        self::assertSame(F::SCOPE, $context->claims()['scope_id']);
        self::assertArrayNotHasKey('company_id', $context->claims());
        self::assertArrayNotHasKey('company_mode', $context->claims());

        $accountClaims = F::claims();
        $accountClaims['audience_cell'] = F::CONTROL_CELL;
        $accountClaims['scope_id'] = null;
        $accountClaims['scope_mode'] = 'system';
        $accountClaims['active_role_id'] = null;
        $accountClaims['active_role_slug'] = null;
        $account = WireContext::fromClaims($accountClaims, (new F())->headerConfig(), accountLevel: true);

        self::assertNull($account->scopeId);
        self::assertTrue($account->scopeMode->isSystem());
    }

    public function testCustomPrefixAndParameterizedScopeClaimsRoundTripAndVerify(): void
    {
        $f = new F();
        $cells = ['ctrl-node', 'alpha-node', 'beta-node'];
        $senderHeaders = new WireHeaderConfig(
            prefix: 'AppWire',
            localCell: 'alpha-node',
            cells: $cells,
            controlPlaneCell: 'ctrl-node',
            signatureSuffix: 'Signature',
            scopeIdClaim: 'tenant_unit_id',
            scopeModeClaim: 'tenant_unit_mode',
        );
        $receiverHeaders = new WireHeaderConfig(
            prefix: 'AppWire',
            localCell: 'beta-node',
            cells: $cells,
            controlPlaneCell: 'ctrl-node',
            signatureSuffix: 'Signature',
            scopeIdClaim: 'tenant_unit_id',
            scopeModeClaim: 'tenant_unit_mode',
        );

        self::assertSame('AppWire-Context', $senderHeaders->context());
        self::assertSame('AppWire-Signature', $senderHeaders->signature());
        self::assertSame('AppWire-Content-Digest', $senderHeaders->digest());
        self::assertSame('AppWire-Operation-Id', $senderHeaders->operationId());
        self::assertSame('AppWire-Idempotency-Key', $senderHeaders->idempotencyKey());
        self::assertSame('AppWire-Deadline-Remaining-Ms', $senderHeaders->deadline());
        self::assertSame('AppWire-Replayed', $senderHeaders->replayed());
        self::assertSame('AppWire-Contract-Hash', $senderHeaders->contractHash());

        $claims = [
            'account_id' => F::ACCOUNT,
            'incarnation' => F::INCARNATION,
            'tenant_unit_id' => F::SCOPE,
            'tenant_unit_mode' => 'scoped',
            'actor_id' => F::ACTOR,
            'active_role_id' => F::ROLE,
            'active_role_slug' => 'unit_operator',
            'role_revision' => 2,
            'policy_epoch' => 11,
            'access_epoch' => 7,
            'org_epoch' => 3,
            'issuer_cell' => 'alpha-node',
            'audience_cell' => 'beta-node',
            'issued_at_unix_ms' => F::NOW,
            'nonce' => '0123456789abcdef',
            'hop_count' => 0,
        ];

        $context = WireContext::fromClaims($claims, $senderHeaders);
        self::assertSame(F::SCOPE, $context->scopeId);
        self::assertSame(ScopeMode::Scoped, $context->scopeMode);
        self::assertArrayHasKey('tenant_unit_id', $context->claims());
        self::assertArrayHasKey('tenant_unit_mode', $context->claims());
        self::assertArrayNotHasKey('scope_id', $context->claims());

        $headerCodec = new WireContextHeader($senderHeaders, new JcsCanonicalizer());
        $decoded = (new WireContextHeader($receiverHeaders, new JcsCanonicalizer()))->decode(
            $headerCodec->encode($context),
            accountLevel: false,
        );
        self::assertSame(F::SCOPE, $decoded->scopeId);
        self::assertSame(ScopeMode::Scoped, $decoded->scopeMode);

        $clock = static fn (): int => F::NOW;
        $sender = new WireProtocol($senderHeaders, $f, $clock, nonceStore: new InMemoryRingNonceStore());
        $receiver = new WireProtocol($receiverHeaders, $f, $clock, nonceStore: new InMemoryRingNonceStore());
        $op = F::operation();

        $request = $sender->request($op, $context, F::OPERATION_ID, F::IDEMPOTENCY_KEY, '{"v":1}', 500, F::TRACE);
        $call = $receiver->verifyRequest($request, $op);

        self::assertSame(F::SCOPE, $call->context->scopeId);
        self::assertSame(ScopeMode::Scoped, $call->context->scopeMode);
        self::assertSame(F::SCOPE, $call->envelope()['context']['tenant_unit_id'] ?? null);
    }

    /** @return iterable<string, array{string, string, array<array-key, string>, string, string, string, string}> */
    public static function invalidHeaderConfigs(): iterable
    {
        yield 'empty cells' => ['AppWire', 'cp', [], 'cp', 'Signature', 'scope_id', 'scope_mode'];
        yield 'associative cells' => ['AppWire', 'cp', ['a' => 'cp'], 'cp', 'Signature', 'scope_id', 'scope_mode'];
        yield 'localCell not in cells' => ['AppWire', 'missing', ['cp', 'app-a'], 'cp', 'Signature', 'scope_id', 'scope_mode'];
        yield 'controlPlaneCell not in cells' => ['AppWire', 'app-a', ['cp', 'app-a'], 'missing', 'Signature', 'scope_id', 'scope_mode'];
        yield 'uppercase cell name' => ['AppWire', 'cp', ['cp', 'AppA'], 'cp', 'Signature', 'scope_id', 'scope_mode'];
        yield 'invalid prefix leading digit' => ['1AppWire', 'cp', ['cp', 'app-a'], 'cp', 'Signature', 'scope_id', 'scope_mode'];
        yield 'invalid signature suffix' => ['AppWire', 'cp', ['cp', 'app-a'], 'cp', 'BadSig', 'scope_id', 'scope_mode'];
        yield 'identical scopeIdClaim and scopeModeClaim' => ['AppWire', 'cp', ['cp', 'app-a'], 'cp', 'Signature', 'unit_claim', 'unit_claim'];
        yield 'uppercase scopeIdClaim' => ['AppWire', 'cp', ['cp', 'app-a'], 'cp', 'Signature', 'ScopeId', 'scope_mode'];
        yield 'reserved claim collision' => ['AppWire', 'cp', ['cp', 'app-a'], 'cp', 'Signature', 'account_id', 'scope_mode'];
    }

    /**
     * @param array<array-key, string> $cells
     */
    #[DataProvider('invalidHeaderConfigs')]
    public function testInvalidHeaderConfigurationsAreRejected(
        string $prefix,
        string $localCell,
        array $cells,
        string $controlPlaneCell,
        string $signatureSuffix,
        string $scopeIdClaim,
        string $scopeModeClaim,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        /** @phpstan-ignore argument.type */
        new WireHeaderConfig(
            prefix: $prefix,
            localCell: $localCell,
            cells: $cells,
            controlPlaneCell: $controlPlaneCell,
            signatureSuffix: $signatureSuffix,
            scopeIdClaim: $scopeIdClaim,
            scopeModeClaim: $scopeModeClaim,
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testWireNamesMatchKernelValuesBeforeCallingWire(): void
    {
        self::assertTrue(KernelStreamingJsonLexer::scan('{}') instanceof JsonObject);
        try {
            KernelStreamingJsonLexer::scan('{"duplicate":1,"duplicate":2}');
        } catch (DuplicateJsonKeyException $exception) {
            self::assertSame(400, $exception->getCode());

            return;
        }
        self::fail('Duplicate JSON keys must throw the public Wire exception.');
    }

    public function testEpochFenceDocblockAndJcsClassAliasesAreClean(): void
    {
        $doc = (new ReflectionClass(EpochFenceReaderInterface::class))->getMethod('assertCurrent')->getDocComment();
        self::assertIsString($doc);
        self::assertStringContainsString('SECURITY DEFINER epoch fence verification routine', $doc);
        self::assertStringNotContainsString('verify_epoch_fence_v1', $doc);
        self::assertStringNotContainsString('acc_epoch_fence', $doc);

        self::assertSame(KernelJcsCanonicalizer::class, (new ReflectionClass(JcsCanonicalizer::class))->getName());
        self::assertSame(KernelJcsDigest::class, (new ReflectionClass(JcsDigest::class))->getName());
        self::assertSame(KernelStreamingJsonLexer::class, (new ReflectionClass(StreamingJsonLexer::class))->getName());
        self::assertSame(KernelJsonObject::class, (new ReflectionClass(JsonObject::class))->getName());
        self::assertSame(KernelDuplicateJsonKeyException::class, (new ReflectionClass(DuplicateJsonKeyException::class))->getName());
    }
}
