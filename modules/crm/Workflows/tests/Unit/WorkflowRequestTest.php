<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Tests\Unit;

use FlexChassis\Runtime\Json\StrictJsonLexicalGuard;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Http\WorkflowHttpBoundary;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkflowRequestTest extends TestCase
{
    #[DataProvider('invalidBodies')]
    public function testInvalidJsonReturnsValidationProblem(string $body): void
    {
        $request = Request::create('/api/v1/processes/definitions', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => 'invalid-json',
        ], content: $body);
        $response = (new WorkflowHttpBoundary())->handle($request, static function (Request $request) {
            try {
                $raw = $request->getContent();
                $decoded = (new StrictJsonLexicalGuard())->decodeStrict($raw);
                (new JcsCanonicalizer())->canonicalize($raw, zeroFloat: true);
            } catch (\Throwable $e) {
                throw new DomainProblem(
                    category: \FlexChassis\Kernel\Problem\ProblemCategory::Validation,
                    errorCode: 'protocol.validation_failed',
                    detail: $e->getMessage(),
                    httpStatusOverride: 422,
                );
            }

            return new \Illuminate\Http\JsonResponse(['data' => $decoded]);
        });

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame('validation_failed', json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error_code']);
    }

    public function testValidJsonPassesCanonicalization(): void
    {
        $request = Request::create('/api/v1/processes/definitions', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => 'valid-json',
        ], content: '{"value":42,"label":"ok"}');
        $response = (new WorkflowHttpBoundary())->handle($request, static function (Request $request) {
            $raw = $request->getContent();
            $decoded = (new StrictJsonLexicalGuard())->decodeStrict($raw);
            $canonical = (new JcsCanonicalizer())->canonicalize($raw, zeroFloat: true);

            return new \Illuminate\Http\JsonResponse([
                'data' => $decoded,
                'canonical' => $canonical,
            ]);
        });

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['value' => 42, 'label' => 'ok'], $payload['data']);
        self::assertSame('{"label":"ok","value":42}', $payload['canonical']);
    }

    public static function invalidBodies(): iterable
    {
        yield 'malformed JSON' => ['{"value":}'];
        yield 'duplicate key' => ['{"value":1,"value":2}'];
        yield 'float literal' => ['{"value":1.5}'];
    }
}
