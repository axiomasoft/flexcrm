<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Tests\Unit;

use ControLLM\Catalog\Ed25519SnapshotSigner;
use ControLLM\Catalog\Ed25519SnapshotVerifier;
use ControLLM\Contracts\Data\ModelCapabilities;
use ControLLM\Contracts\Data\ModelSpec;
use ControLLM\Contracts\Data\RateCardEntry;
use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Contracts\Exceptions\InvalidRateCardSignatureException;
use ControLLM\Contracts\Exceptions\UnprovableUpperBoundException;
use ControLLM\Contracts\Math\DualValuationCalculator;
use ControLLM\Contracts\Math\OutputClampingCalculator as ModelClamping;
use DateTimeImmutable;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\DuplicateJsonKeyException;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use FlexCrm\Modules\AiMetering\Domain\OutputClampingCalculator;
use FlexCrm\Modules\AiMetering\Domain\ProviderReceipt;
use FlexCrm\Modules\AiMetering\Domain\SignedRateCard;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AiMeteringPricingTest extends TestCase
{
    public function test_only_ed25519_authenticates_the_complete_canonical_rate_card(): void
    {
        $jcs = new JcsCanonicalizer();
        $keys = sodium_crypto_sign_keypair();
        $card = (new Ed25519SnapshotSigner())->sign($this->card(), base64_encode(sodium_crypto_sign_secretkey($keys)));
        $payload = $jcs->canonicalize(json_encode($card->unsignedPayload(), JSON_THROW_ON_ERROR), true);
        $signature = bin2hex(base64_decode($card->signature, true));
        $key = base64_encode(sodium_crypto_sign_publickey($keys));
        $verifier = new SignedRateCard(new Ed25519SnapshotVerifier(), $jcs);

        self::assertSame($card->snapshotSha256, $verifier->verify($payload, $card->keyId, $signature, $key)->snapshotSha256);
        $this->expectException(InvalidRateCardSignatureException::class);
        $verifier->verify(str_replace('1000000', '1000001', $payload), $card->keyId, $signature, $key);
    }

    public function test_duplicate_signed_rate_keys_are_rejected_before_verification(): void
    {
        $verifier = new SignedRateCard(new Ed25519SnapshotVerifier(), new JcsCanonicalizer());
        $this->expectException(DuplicateJsonKeyException::class);
        $verifier->verify('{"key_id":"first","key_id":"second"}', 'first', str_repeat('0', 128), 'unused');
    }

    public function test_clamps_the_sum_and_rounds_one_millisecond_up_to_a_billable_second(): void
    {
        $model = new ModelSpec('provider', 'model', new ModelCapabilities(100, 10, supportsReasoning: true,
            maxReasoningTokens: 4, jointOutputAndReasoningCap: true, supportsAudio: true));
        $calculator = $this->calculator();
        $bound = $calculator->clamp($this->card(), $model, 1, 10, 4, 1, 0, '800', '100');
        self::assertSame(['output' => 2, 'reasoning' => 4, 'credits' => '800'], $bound);
        self::assertSame(1, (new DualValuationCalculator())->ceilMs(1, 60));
        $modelBound = $calculator->clamp($this->card(), $model, 1, 10, 4, 0, 0, '100000', '100');
        self::assertSame(10, $modelBound['output'] + $modelBound['reasoning']);
    }

    public function test_unprovable_reasoning_cap_is_refused(): void
    {
        $model = new ModelSpec('provider', 'model', new ModelCapabilities(100, 10, supportsReasoning: true));
        $this->expectException(UnprovableUpperBoundException::class);
        $this->calculator()->clamp($this->card(), $model, 1, 10, null, 0, 0, '100000', '100');
    }

    public function test_receipt_requires_the_digest_and_exact_dispatch_fence(): void
    {
        $payload = (object) [
            'physical_call_id' => 'provider-call-1', 'dispatch_fence' => 2, 'prompt_tokens' => 1,
            'completion_tokens' => 2, 'reasoning_tokens' => 3,
        ];
        $canonical = (new JcsCanonicalizer())->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR), true);
        $scope = new MeteringScope('account', 'company', 'incarnation');
        $input = ['receipt' => $payload, 'receipt_sha256' => hash('sha256', $canonical), 'dispatch_fence' => 2];
        $request = new MeteringRequest($scope, 'digest', WireDeadlineBudget::start(3_000), $input);
        self::assertSame('provider-call-1', ProviderReceipt::fromRequest($request)->physicalCall);

        $payload->completion_tokens = 4;
        $this->expectException(InvalidArgumentException::class);
        ProviderReceipt::fromRequest($request);
    }

    private function calculator(): OutputClampingCalculator
    {
        return new OutputClampingCalculator(new ModelClamping(), new DualValuationCalculator());
    }

    private function card(): RateCardSnapshot
    {
        return new RateCardSnapshot('july', 'central', 'test-key', new DateTimeImmutable('2026-07-01T00:00:00Z'),
            new DateTimeImmutable('2026-08-01T00:00:00Z'), [
                new RateCardEntry('provider', 'model', textInputMicrosPerMillion: 1_000_000, textOutputMicrosPerMillion: 1_000_000,
                    reasoningMicrosPerMillion: 1_000_000, audioInputMicrosPerMinute: 60),
            ]);
    }
}
