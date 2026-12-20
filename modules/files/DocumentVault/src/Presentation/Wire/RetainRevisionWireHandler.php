<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Wire;

use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\DocumentVault\Application\Actions\RetainRevisionAction;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

#[Operation(id: 'files.revisions.retain', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    transactional: false, summary: 'Protect an exact clean revision and durably record its receipt.')]
#[ExposeWire(path: '/internal/v1/files/revisions/retain', allowedCallers: ['crm', 'messenger'])]
final readonly class RetainRevisionWireHandler
{
    public const string PATH = '/internal/v1/files/revisions/retain';

    public function __construct(private RetainRevisionAction $retention, private WireProtocol $protocol) {}

    public static function operation(): WireOperation
    {
        return new WireOperation('files.revisions.retain', 'POST', self::PATH);
    }

    #[\NoDiscard]
    public function execute(Request $request): Response
    {
        return ResolvePointerWireHandler::dispatch($request, $this->protocol, self::operation(), $this->retention->execute(...));
    }
}
