<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Unit;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Tasks\Application\Wakeup\WakeupWireCommand;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\WakeupTenantSelection;
use FlexCrm\Modules\Tasks\Presentation\Wire\WakeupScheduleWireController;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';
require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';

#[Group('WakeupAndSavedViews')]
final class WakeupWireAdmissionTest extends TestCase
{
    public function testCommsSignatureAdmitsAndSignsTheResponse(): void
    {
        $port = $this->createMock(WakeupWireCommand::class);
        $port->expects(self::once())->method('apply')->willReturnCallback(static function (WireCall $call): WireResult {
            self::assertSame('comms', $call->context->issuerCell);

            return WireResult::applied((object) ['wakeup_id' => WireFixture::OPERATION_ID]);
        });
        $fixture = new WireFixture();
        $controller = $this->controller($fixture, $port);
        $signed = $this->signed($fixture, 'comms');
        $request = $this->request($signed);
        self::assertSame(WireFixture::ACCOUNT, $controller->admit($request)->identity?->id);
        $response = $controller($request);
        $receipt = $this->protocol($fixture, 'comms')->verifyResponse($signed, 'crm',
            new WireResponse($response->getStatusCode(), $response->headers->all(), $response->getContent()));
        self::assertInstanceOf(WireReceipt::class, $receipt);
        self::assertSame(WireFixture::OPERATION_ID, $receipt->result->data?->wakeup_id);
    }

    public function testAnotherSignedCellCannotScheduleWakeups(): void
    {
        $port = $this->createMock(WakeupWireCommand::class);
        $port->expects(self::never())->method('apply');
        $fixture = new WireFixture();
        $controller = $this->controller($fixture, $port);
        try {
            $controller->admit($this->request($this->signed($fixture, 'files')));
            self::fail('Expected caller cell rejection.');
        } catch (HttpResponseException $error) {
            self::assertSame(403, $error->getResponse()->getStatusCode());
        }
    }

    private function controller(WireFixture $fixture, WakeupWireCommand $port): WakeupScheduleWireController
    {
        $projection = $this->createStub(Repository::class);
        $projection->method('get')->willReturn([
            'state' => 'active', 'resource_ref' => 'pg:fixture', 'incarnation' => WireFixture::INCARNATION, 'route_revision' => '1',
        ]);
        $cache = $this->createStub(Factory::class);
        $cache->method('store')->willReturn($projection);
        $protocol = $this->protocol($fixture, 'crm');

        return new WakeupScheduleWireController($protocol,
            new WireClient($protocol, $this->createStub(WireTransportInterface::class), static fn (): array => []),
            new WakeupTenantSelection($cache), $port);
    }

    private function signed(WireFixture $fixture, string $issuer): WireRequest
    {
        $operation = new WireOperation(WakeupScheduleWireController::OPERATION, 'POST', WakeupScheduleWireController::PATH);

        $protocol = $this->protocol($fixture, $issuer);

        return $protocol->request(
            $operation,
            WireContext::fromClaims(array_replace(WireFixture::claims(), ['issuer_cell' => $issuer, 'audience_cell' => 'crm']), $protocol->headers),
            WireFixture::OPERATION_ID,
            WireFixture::IDEMPOTENCY_KEY,
            '{"dedupe_key":"test"}',
            500,
            WireFixture::TRACE,
        );
    }

    private function protocol(WireFixture $fixture, string $cell): WireProtocol
    {
        return new WireProtocol(
            new WireHeaderConfig('FlexCrm', $cell, ['central', 'crm', 'files', 'messenger', 'comms', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig'),
            $fixture,
            static fn (): int => WireFixture::NOW,
            static fn (): int => 0,
        );
    }

    private function request(WireRequest $signed): Request
    {
        $request = Request::create($signed->path, $signed->method, content: $signed->body);
        $request->headers->add($signed->headers);

        return $request;
    }
}
