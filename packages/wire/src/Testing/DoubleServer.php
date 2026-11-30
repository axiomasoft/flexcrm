<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Testing;

use Closure;
use FlexChassis\Wire\Client\WireTransportException;
use FlexChassis\Wire\Server\CommandInProgressException;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;

final readonly class DoubleServer
{
    /** @param (Closure(WireCall): WireResult)|null $handler */
    public function __construct(
        private WireProtocol $protocol,
        private WireOperation $operation,
        private ?Closure $handler = null,
    ) {}

    public function receive(WireRequest $request, ?FaultMode $fault = null): WireResponse
    {
        if ($fault === FaultMode::Timeout) {
            throw WireTransportException::timeout();
        }

        try {
            $call = $this->protocol->verifyRequest($request, $this->operation);
        } catch (WireError $error) {
            return $this->protocol->badRequest($error);
        }

        $result = match ($fault) {
            FaultMode::CommandInProgress => $this->protocol->failure(new CommandInProgressException(), $call->traceparent),
            FaultMode::Unavailable => $this->protocol->failure(WireTransportException::unavailable(), $call->traceparent),
            FaultMode::EpochDrift => $this->protocol->failure(
                new WireError('wire.policy_epoch_changed', 409, 'Authorization changed while preparing the command.', true),
                $call->traceparent,
            ),
            FaultMode::Replay => WireResult::applied($call->payload())->asReplay(),
            default => $this->handler === null ? WireResult::applied($call->payload()) : ($this->handler)($call),
        };

        $response = $this->protocol->response($call, $result);
        if ($fault === FaultMode::InvalidSignature) {
            return new WireResponse($response->status, $response->headers, str_replace(';sig=', ';sig=0', $response->body));
        }

        return $response;
    }
}
