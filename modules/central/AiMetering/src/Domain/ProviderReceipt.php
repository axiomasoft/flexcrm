<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Domain;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use InvalidArgumentException;
use stdClass;

final readonly class ProviderReceipt
{
    private const array REQUIRED = ['physical_call_id', 'dispatch_fence', 'prompt_tokens', 'completion_tokens', 'reasoning_tokens'];
    private const array OPTIONAL = ['overdraft', 'audio_input_ms', 'audio_output_ms'];

    private function __construct(
        public string $digest,
        public string $canonical,
        public string $physicalCall,
        public int $prompt,
        public int $completion,
        public int $reasoning,
        public int $audioInput,
        public int $audioOutput,
        public bool $overdraft,
    ) {}

    public static function fromRequest(MeteringRequest $request): self
    {
        $receipt = $request->input['receipt'] ?? null;
        $digest = $request->sha256('receipt_sha256');
        if (!$receipt instanceof stdClass || ($receipt->dispatch_fence ?? null) !== $request->fence()) {
            throw new InvalidArgumentException('Missing or unbound provider receipt.');
        }
        $fields = array_keys((array) $receipt);
        if (array_diff(self::REQUIRED, $fields) || array_diff($fields, self::REQUIRED, self::OPTIONAL)) {
            throw new InvalidArgumentException('Invalid provider receipt fields.');
        }
        $physicalCall = $receipt->physical_call_id;
        $overdraft = $receipt->overdraft ?? false;
        if (!is_string($physicalCall) || $physicalCall === '' || strlen($physicalCall) > 128
            || preg_match('/[\x00-\x1f\x7f]/', $physicalCall) === 1 || !is_bool($overdraft)
            || (property_exists($receipt, 'overdraft') && $receipt->overdraft === null)) {
            throw new InvalidArgumentException('Invalid provider receipt identity.');
        }
        $canonical = (new JcsCanonicalizer())->canonicalize(json_encode($receipt, JSON_THROW_ON_ERROR), zeroFloat: true);
        if (!hash_equals($digest, hash('sha256', $canonical))) {
            throw new InvalidArgumentException('Provider receipt digest mismatch.');
        }

        return new self($digest, $canonical, $physicalCall, self::counter($receipt->prompt_tokens),
            self::counter($receipt->completion_tokens), self::counter($receipt->reasoning_tokens),
            self::counter(property_exists($receipt, 'audio_input_ms') ? $receipt->audio_input_ms : 0),
            self::counter(property_exists($receipt, 'audio_output_ms') ? $receipt->audio_output_ms : 0), $overdraft);
    }

    public static function counter(mixed $value): int
    {
        if (!is_int($value) || $value < 0 || $value > 100_000_000) {
            throw new InvalidArgumentException('Invalid usage ceiling or receipt counter.');
        }

        return $value;
    }
}
