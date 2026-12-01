<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Tests\Unit;

use FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Http\WorkflowHttpBoundary;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Http\WorkflowRequest;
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
            return WorkflowRequest::json(WorkflowRequest::input($request, ['value' => 'required']));
        });

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame('validation_failed', json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error_code']);
    }

    public static function invalidBodies(): iterable
    {
        yield 'malformed JSON' => ['{"value":}'];
        yield 'duplicate key' => ['{"value":1,"value":2}'];
        yield 'float literal' => ['{"value":1.5}'];
    }
}
