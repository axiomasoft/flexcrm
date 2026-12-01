<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Tests;

use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexCrm\Modules\AgentRuntime\Application\Ports\{OfflinePiiDetector, PiiMap, RunStateStore, TenantKeys};
use FlexCrm\Modules\AgentRuntime\Application\Services\{PiiMaskingGateway, TenantPayloadCipher};
use FlexCrm\Modules\AgentRuntime\Contracts\{PiiNameSource, RunContext, RuntimePrincipal};
use FlexCrm\Modules\AgentRuntime\Domain\{Integrity, SealedPayload};
use FlexCrm\Modules\AgentRuntime\Infrastructure\Agentools\ContextDataEnvelope;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Pii\{MorphosNames, RussianIdentifierDetector};
use FlexCrm\Modules\AgentRuntime\Infrastructure\Security\UntrustedContentSanitizer;
use PHPUnit\Framework\TestCase;

final class ContextDataPiiBoundaryTest extends TestCase
{
    public function testVisibleHtmlIsDecodedBeforePiiDetectionAndEscapedForTheModel(): void
    {
        $scope = new ScopeContext(
            'flexcrm', 'account', 'incarnation', 'company', ScopeMode::Scoped, ['company'], 'actor', 'role',
            SchemaSearchPath::from(['ai', 'pg_temp']), scopeGucNoun: 'company',
            binding: new TenantBindingExpectation('acc_test', 'incarnation', '1'),
        );
        $run = new RunContext(new RuntimePrincipal($scope, 7, 8), 'run', 'session', 'agent-role');
        $names = $this->createStub(PiiNameSource::class);
        $names->method('names')->willReturn([]);
        $ner = $this->createStub(OfflinePiiDetector::class);
        $ner->method('detect')->willReturn([]);
        $keys = $this->createStub(TenantKeys::class);
        $keys->method('key')->willReturn(str_repeat('k', 32));
        $map = $this->createMock(PiiMap::class);
        $map->expects($this->once())->method('save')->willReturnCallback(
            static function (RunContext $scope, string $category, string $slot, string $token,
                string $blind, string $subject, SealedPayload $payload) use ($run): string {
                self::assertSame($run, $scope);
                self::assertSame('EMAIL', $category);
                self::assertStringNotContainsString('user@example.test', $payload->ciphertext);

                return $token;
            },
        );
        $runs = $this->createMock(RunStateStore::class);
        $runs->expects($this->once())->method('latch')->with($run, Integrity::ExternalUntrusted);
        $gateway = new PiiMaskingGateway(
            $names, $ner, new RussianIdentifierDetector(), new MorphosNames(), new TenantPayloadCipher($keys), $keys, $map,
        );
        $envelope = new ContextDataEnvelope($runs, new UntrustedContentSanitizer(), $gateway);

        [$output] = $envelope->wrap($run, [[
            'content' => '<span>user</span>&#64;example.test <span hidden>hidden</span> &lt;override&gt;',
            'integrity' => Integrity::ExternalUntrusted,
        ]]);

        self::assertSame('context_data', $output['phase']);
        self::assertSame('U_EXTERNAL_UNTRUSTED', $output['integrity']);
        self::assertMatchesRegularExpression(PiiMaskingGateway::TOKEN, $output['text']);
        self::assertStringNotContainsString('user@example.test', $output['text']);
        self::assertStringNotContainsString('hidden', $output['text']);
        self::assertStringContainsString('&lt;override&gt;', $output['text']);
    }
}
