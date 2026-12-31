<?php

declare(strict_types=1);

namespace FlexCrm\Box\ControlPlane;

use FlexCMS\Kernel\Json\JcsCanonicalizer;
use InvalidArgumentException;
use RuntimeException;

/**
 * Local control plane for ModularBox deployments.
 * Replaces the cloud central cell with in-process `entitlements.*`, `quotas.*`, and `ai-metering.*`.
 */
final class BoxControlPlane
{
    public const string ENTITLEMENTS_DOMAIN_PREFIX = "flexcrm.box.entitlements.v1\n";

    /** @var array<string, true> */
    private array $activeSeats = [];

    private int $usedPromptTokens = 0;

    private int $usedCompletionTokens = 0;

    /** @var list<array{operation_id: string, prompt_tokens: int, completion_tokens: int, total_tokens: int}> */
    private array $aiUsageLog = [];

    public function __construct(
        private readonly BoxLicenseConfig $license,
        private readonly JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /**
     * @return array{
     *     mode: string,
     *     account_id: string,
     *     plan_code: string,
     *     enabled_modules: list<string>,
     *     max_seats: int,
     *     max_storage_bytes: int,
     *     ai_token_budget_monthly: int,
     *     expires_at: string,
     *     signature: ?string,
     *     signing_kid: ?string,
     * }
     */
    public function entitlementsSnapshot(?string $secretKeyBase64 = null, ?string $signingKid = null): array
    {
        $modules = $this->license->enabledModules;
        sort($modules, SORT_STRING);

        $payload = [
            'account_id' => $this->license->accountId,
            'ai_token_budget_monthly' => $this->license->aiTokenBudgetMonthly,
            'enabled_modules' => $modules,
            'expires_at' => $this->license->expiresAtIso,
            'max_seats' => $this->license->maxSeats,
            'max_storage_bytes' => $this->license->maxStorageBytes,
            'mode' => 'box_control_plane',
            'plan_code' => $this->license->planCode,
        ];

        $signature = null;
        if ($secretKeyBase64 !== null && $secretKeyBase64 !== '') {
            $secret = base64_decode(trim($secretKeyBase64), true);
            if (! is_string($secret) || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
                throw new RuntimeException('Invalid Ed25519 secret key length for entitlements signing.');
            }
            $canonical = self::ENTITLEMENTS_DOMAIN_PREFIX.$this->canonicalizer->canonicalizeValue($payload);
            $signature = base64_encode(sodium_crypto_sign_detached($canonical, $secret));
        }

        return $payload + [
            'signature' => $signature,
            'signing_kid' => $signingKid,
        ];
    }

    public function hasEntitlement(string $moduleOrCapability): bool
    {
        return in_array($moduleOrCapability, $this->license->enabledModules, true);
    }

    /**
     * @return array{acquired: bool, user_id: string, seats_used: int, seats_limit: int}
     */
    public function acquireSeat(string $userId): array
    {
        $normalized = trim($userId);
        if ($normalized === '') {
            throw new InvalidArgumentException('Seat userId must be non-empty.');
        }

        if (! isset($this->activeSeats[$normalized]) && count($this->activeSeats) >= $this->license->maxSeats) {
            throw new RuntimeException(sprintf(
                'ModularBox seat quota exceeded (%d/%d).',
                count($this->activeSeats),
                $this->license->maxSeats,
            ));
        }

        $this->activeSeats[$normalized] = true;

        return [
            'acquired' => true,
            'user_id' => $normalized,
            'seats_used' => count($this->activeSeats),
            'seats_limit' => $this->license->maxSeats,
        ];
    }

    /**
     * @return array{released: bool, user_id: string, seats_used: int, seats_limit: int}
     */
    public function releaseSeat(string $userId): array
    {
        $normalized = trim($userId);
        $existed = isset($this->activeSeats[$normalized]);
        unset($this->activeSeats[$normalized]);

        return [
            'released' => $existed,
            'user_id' => $normalized,
            'seats_used' => count($this->activeSeats),
            'seats_limit' => $this->license->maxSeats,
        ];
    }

    /**
     * @return array{seats_used: int, seats_limit: int, seats_available: int, max_storage_bytes: int}
     */
    public function quotaStatus(): array
    {
        $used = count($this->activeSeats);

        return [
            'seats_used' => $used,
            'seats_limit' => $this->license->maxSeats,
            'seats_available' => max(0, $this->license->maxSeats - $used),
            'max_storage_bytes' => $this->license->maxStorageBytes,
        ];
    }

    /**
     * @return array{operation_id: string, prompt_tokens: int, completion_tokens: int, total_tokens: int, budget_used: int, budget_limit: int}
     */
    public function recordAiUsage(string $operationId, int $promptTokens, int $completionTokens): array
    {
        if (trim($operationId) === '') {
            throw new InvalidArgumentException('AI metering operationId must be non-empty.');
        }
        if ($promptTokens < 0 || $completionTokens < 0) {
            throw new InvalidArgumentException('AI token counts must be non-negative integers.');
        }

        $total = $promptTokens + $completionTokens;
        $currentUsed = $this->usedPromptTokens + $this->usedCompletionTokens;
        if ($currentUsed + $total > $this->license->aiTokenBudgetMonthly) {
            throw new RuntimeException(sprintf(
                'ModularBox monthly AI token budget exceeded (%d + %d > %d).',
                $currentUsed,
                $total,
                $this->license->aiTokenBudgetMonthly,
            ));
        }

        $this->usedPromptTokens += $promptTokens;
        $this->usedCompletionTokens += $completionTokens;
        $this->aiUsageLog[] = [
            'operation_id' => $operationId,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $total,
        ];

        return [
            'operation_id' => $operationId,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $total,
            'budget_used' => $this->usedPromptTokens + $this->usedCompletionTokens,
            'budget_limit' => $this->license->aiTokenBudgetMonthly,
        ];
    }

    /**
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int, budget_limit: int, budget_remaining: int, entries: int}
     */
    public function aiMeteringSummary(): array
    {
        $total = $this->usedPromptTokens + $this->usedCompletionTokens;

        return [
            'prompt_tokens' => $this->usedPromptTokens,
            'completion_tokens' => $this->usedCompletionTokens,
            'total_tokens' => $total,
            'budget_limit' => $this->license->aiTokenBudgetMonthly,
            'budget_remaining' => max(0, $this->license->aiTokenBudgetMonthly - $total),
            'entries' => count($this->aiUsageLog),
        ];
    }
}
