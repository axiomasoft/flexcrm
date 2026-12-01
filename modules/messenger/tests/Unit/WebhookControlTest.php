<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode};
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Audit\Application\Webhooks\Ports\{WebhookControlStore, WebhookSecretCipher};
use FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookControl;
use FlexCrm\Modules\Audit\Application\Webhooks\WebhookProblem;
use PHPUnit\Framework\TestCase;

final class WebhookControlTest extends TestCase
{
    private const string ID = '0194f3a3-0000-7000-8000-000000000311';

    public function testCreateEncryptsTheSecretAndPassesAClosedCanonicalCommand(): void
    {
        $store = $this->createMock(WebhookControlStore::class);
        $cipher = $this->createMock(WebhookSecretCipher::class);
        $scope = $this->scope();
        $secret = str_repeat('s', 32);
        $input = ['event_types' => ['comms.message.posted'], 'target_url' => 'https://example.org/hook',
            'signing_secret' => base64_encode($secret)];
        $body = json_encode($input, JSON_THROW_ON_ERROR);
        $cipher->expects($this->once())->method('encrypt')->with($secret, $scope->accountId, $scope->scopeId, self::ID)
            ->willReturn("encrypted\0");
        $store->expects($this->once())->method('create')
            ->with($scope, self::ID, 'at1:create', $this->callback(static fn ($hash) => strlen($hash) === 64), [
                'event_types' => $input['event_types'], 'target_url' => $input['target_url'],
                'signing_secret_encrypted' => bin2hex("encrypted\0"),
            ])->willReturn(['id' => self::ID, 'revision' => 1]);
        $control = new WebhookControl($store, $cipher, (new JcsCanonicalizer())->canonicalize(...));
        self::assertSame(['id' => self::ID, 'revision' => 1],
            $control->execute($scope, 'create', self::ID, 'at1:create', null, $body));
    }

    public function testReplayRequiresAnExactRevisionAndAnIdempotencyKey(): void
    {
        $store = $this->createMock(WebhookControlStore::class);
        $cipher = $this->createStub(WebhookSecretCipher::class);
        $scope = $this->scope();
        $store->expects($this->once())->method('mutate')
            ->with($scope, 'replay', self::ID, 'at1:replay', $this->anything(), '4', [])
            ->willReturn(['id' => self::ID, 'status' => 'pending', 'revision' => 5]);
        $control = new WebhookControl($store, $cipher, (new JcsCanonicalizer())->canonicalize(...));
        foreach ([[null, null, 400], ['at1:replay', '"*"', 428]] as [$key, $etag, $status]) {
            try {
                $control->execute($scope, 'replay', self::ID, $key, $etag, '');
                self::fail('Replay admission accepted a missing or wildcard concurrency header.');
            } catch (WebhookProblem $e) {
                self::assertSame($status, $e->status);
            }
        }
        self::assertSame('pending', $control->execute($scope, 'replay', self::ID, 'at1:replay', '"4"', '')['status']);
    }

    private function scope(): ScopeContext
    {
        return new ScopeContext('flexcrm', self::ID, 'incarnation', self::ID, ScopeMode::Scoped, [self::ID],
            self::ID, self::ID, SchemaSearchPath::from(['comms']));
    }
}
