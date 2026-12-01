<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Tests\ModelTransports;

use FlexCrm\Modules\AgentRuntime\Contracts\RuntimeFailure;
use FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports\Anthropic\{PromptCache, Transport};
use FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports\{ModelHttp, OpenAiCompatibleTransport, ProviderEndpoint, UncertainProviderResponse};
use PHPUnit\Framework\TestCase;

final class ModelTransportTest extends TestCase
{
    private const TRACE = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
    private string $key;

    protected function setUp(): void
    {
        $this->key = tempnam(sys_get_temp_dir(), 'agenthub-test-');
        file_put_contents($this->key, "sk-agenthub-flexcrm.test-key\n");
    }

    protected function tearDown(): void
    {
        unlink($this->key);
    }

    public function testDroppedPostReconcilesTheOriginalJobWithoutDispatchingAgain(): void
    {
        $http = $this->createMock(ModelHttp::class);
        $calls = [];
        $job = '1923ab43-cfa1-4b96-a9f9-66654d6ae399';
        $http->expects($this->exactly(3))->method('request')->willReturnCallback(
            function (string $method, string $url, array $headers, ?string $body) use (&$calls, $job): array {
                $calls[] = [$method, $url];
                self::assertSame('intent-1', $headers['Idempotency-Key']);
                self::assertSame(self::TRACE, $headers['traceparent']);
                self::assertSame('Bearer sk-agenthub-flexcrm.test-key', $headers['Authorization']);
                if ($method === 'POST') {
                    self::assertFalse(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['stream']);
                    throw new UncertainProviderResponse('simulated timeout after acceptance');
                }

                return ['job_id' => $job, 'status' => 'COMPLETED'] + (str_ends_with($url, '/result') ? ['output' => 'masked result'] : []);
            }
        );
        $transport = new OpenAiCompatibleTransport($http, new ProviderEndpoint('http://agent-hub:8080/v1', $this->key, false, true));
        $response = $transport->generate('chat', ['messages' => []], 'intent-1', self::TRACE, hrtime(true) + 10_000_000_000);

        self::assertSame('masked result', $response['choices'][0]['message']['content']);
        self::assertSame([
            ['POST', 'http://agent-hub:8080/v1/chat/completions'],
            ['GET', 'http://agent-hub:8080/v1/jobs/by-idempotency/intent-1'],
            ['GET', "http://agent-hub:8080/v1/jobs/{$job}/result"],
        ], $calls);
    }

    public function testResponsesAndLocalDocumentIngestUseTheirNativeEndpoints(): void
    {
        $http = $this->createMock(ModelHttp::class);
        $urls = [];
        $http->expects($this->exactly(2))->method('request')->willReturnCallback(
            function (string $method, string $url, array $headers, string $body) use (&$urls): array {
                $urls[] = $url;
                self::assertSame('POST', $method);
                self::assertSame(self::TRACE, $headers['traceparent']);
                if (str_ends_with($url, '/documents/analyze')) {
                    self::assertSame('intent-3', $headers['Idempotency-Key']);
                    self::assertStringStartsWith('multipart/form-data; boundary=', $headers['Content-Type']);
                    self::assertStringContainsString('name="files[]"; filename="input.xml"', $body);
                    self::assertStringContainsString('name="execution_mode"', $body);
                } else {
                    self::assertSame('intent-2', $headers['Idempotency-Key']);
                }

                return ['id' => 'job'];
            }
        );
        $transport = new OpenAiCompatibleTransport($http, new ProviderEndpoint('http://agent-hub:8080', $this->key, false, true));
        $deadline = hrtime(true) + 10_000_000_000;
        $transport->generate('responses', ['input' => 'Masked'], 'intent-2', self::TRACE, $deadline);
        $transport->analyze('xml', '<fixture/>', 'Masked', 'intent-3', self::TRACE, $deadline);

        self::assertSame(['http://agent-hub:8080/v1/responses', 'http://agent-hub:8080/v1/documents/analyze'], $urls);
    }

    public function testNativeAnthropicKeepsTheSerializedStaticPrefixAcrossTenTurns(): void
    {
        $http = $this->createMock(ModelHttp::class);
        $prefix = null;
        $http->expects($this->exactly(10))->method('request')->willReturnCallback(
            function (string $method, string $url, array $headers, string $body) use (&$prefix): array {
                self::assertSame('https://api.anthropic.com/v1/messages', $url);
                self::assertSame(self::TRACE, $headers['traceparent']);
                $wire = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
                $serialized = json_encode([$wire['tools'], $wire['system']], JSON_THROW_ON_ERROR);
                $prefix ??= $serialized;
                self::assertSame($prefix, $serialized);
                self::assertSame('1h', $wire['tools'][0]['cache_control']['ttl']);
                self::assertArrayNotHasKey('cache_control', $wire['tools'][1]);
                self::assertSame('1h', $wire['system'][0]['cache_control']['ttl']);
                self::assertSame('5m', $wire['messages'][2]['content'][0]['cache_control']['ttl']);
                self::assertSame('5m', $wire['messages'][count($wire['messages']) - 2]['content'][0]['cache_control']['ttl']);

                return ['id' => 'msg_test'];
            }
        );
        $transport = new Transport($http, new ProviderEndpoint('https://api.anthropic.com', $this->key, false));
        $messages = [
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Question']]],
            ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'toolu_one', 'name' => 'pinned', 'input' => new \stdClass()]]],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_one', 'content' => 'Result']]],
        ];
        for ($turn = 0; $turn < 10; $turn++) {
            $messages[] = ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Answer']]];
            $messages[] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => "Question {$turn}"]]];
            $wire = (new PromptCache)->apply([
                'model' => 'claude-test',
                'tools' => [['name' => 'pinned'], ['name' => 'deferred', 'defer_loading' => true]],
                'system' => [['type' => 'text', 'text' => 'Static instructions']],
                'messages' => $messages,
            ]);
            $transport->generate($wire, self::TRACE, hrtime(true) + 10_000_000_000);
        }
    }

    public function testDeferredToolWithCacheControlIsRejectedBeforeIo(): void
    {
        $http = $this->createMock(ModelHttp::class);
        $http->expects($this->never())->method('request');
        $transport = new Transport($http, new ProviderEndpoint('https://api.anthropic.com', $this->key, false));
        $this->expectException(RuntimeFailure::class);
        $transport->generate([
            'model' => 'claude-test',
            'tools' => [['defer_loading' => true, 'cache_control' => ['type' => 'ephemeral']]],
        ], self::TRACE, hrtime(true) + 10_000_000_000);
    }

    public function testProxymaCannotBeConfiguredForModels(): void
    {
        $this->expectException(RuntimeFailure::class);
        new ProviderEndpoint('https://api.anthropic.com', $this->key, true);
    }
}
