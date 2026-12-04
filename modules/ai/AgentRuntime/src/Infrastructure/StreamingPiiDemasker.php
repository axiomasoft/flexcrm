<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure;

use Closure;
use FlexCrm\Modules\AgentRuntime\Application\Services\PiiVaultGateway;

/**
 * Streaming 152-FZ PII demasking finite state machine (`03 §4.2`).
 *
 * Uses a bounded `tailBuffer` (`MAX_TOKEN_BYTES = 48`) to reassemble `[[PII:<CATEGORY>:<shortId>[:<case>]]]`
 * placeholders split across arbitrary SSE/WebSocket chunk boundaries (1, 2, 3, 7 bytes, etc.)
 * while flushing ordinary bracket sequences such as `[№12]` immediately without stalling.
 */
final class StreamingPiiDemasker
{
    public const int MAX_TOKEN_BYTES = 48;
    public const string TOKEN_PREFIX = '[[PII:';

    private const string COMPLETE_TOKEN_REGEX = '/\A\[\[PII:(PERSON|PHONE|EMAIL|INN_FL|SNILS|PASSPORT_RF|CARD_PAN|ADDRESS):([a-z][a-z0-9_-]{1,19})(?::(nom|gen|dat|acc|ins|pre))?\]\]\z/';
    private const string PARTIAL_TOKEN_REGEX = '/\A\[\[PII:[A-Z_]{0,16}(?::(?:[a-z][a-z0-9_-]{0,19}(?::[a-z]{0,3})?)?)?(?:\]{1,2})?\z/';

    private string $tailBuffer = '';
    private int $tokensResolved = 0;
    private int $tokensFailedClosed = 0;

    /**
     * @param Closure(string, string, ?string): ?string $tokenResolver
     *        `(string $piiCategory, string $tokenShortId, ?string $grammaticalCase): ?string`
     */
    public function __construct(
        private readonly Closure $tokenResolver,
        private readonly string $fallbackPlaceholder = '[PII_UNAVAILABLE]',
    ) {}

    /**
     * Convenience factory binding `PiiVaultGateway::resolveToken()` for a fixed `(accountId, companyId)` scope.
     */
    #[\NoDiscard]
    public static function forPiiVaultGateway(
        PiiVaultGateway $gateway,
        string $accountId,
        string $companyId,
        string $fallbackPlaceholder = '[PII_UNAVAILABLE]',
    ): self {
        return new self(
            tokenResolver: static fn (string $category, string $shortId, ?string $case): ?string => $gateway->resolveToken(
                accountId: $accountId,
                companyId: $companyId,
                category: $category,
                tokenShortId: $shortId,
                grammaticalCase: $case,
            ),
            fallbackPlaceholder: $fallbackPlaceholder,
        );
    }

    /**
     * Feeds an arbitrary byte chunk from SSE/WebSocket stream and returns immediately emittable plaintext.
     */
    #[\NoDiscard]
    public function feed(string $chunk): string
    {
        if ($chunk === '') {
            return '';
        }

        $output = '';
        $length = strlen($chunk);

        for ($i = 0; $i < $length; ++$i) {
            $byte = $chunk[$i];

            // Fast path: when buffer is empty and byte cannot start `[[PII:`, emit immediately with zero buffering.
            if ($this->tailBuffer === '' && $byte !== '[') {
                $output .= $byte;
                continue;
            }

            $this->tailBuffer .= $byte;

            while ($this->tailBuffer !== '' && ! $this->couldBeTokenPrefix($this->tailBuffer)) {
                $output .= $this->tailBuffer[0];
                $this->tailBuffer = substr($this->tailBuffer, 1);
            }

            if ($this->tailBuffer !== '' && str_ends_with($this->tailBuffer, ']]')) {
                if (preg_match(self::COMPLETE_TOKEN_REGEX, $this->tailBuffer, $matches) === 1) {
                    $resolved = ($this->tokenResolver)(
                        $matches[1],
                        $matches[2],
                        $matches[3] ?? null,
                    );

                    if ($resolved !== null) {
                        $output .= $resolved;
                        ++$this->tokensResolved;
                    } else {
                        $output .= $this->fallbackPlaceholder;
                        ++$this->tokensFailedClosed;
                    }
                    $this->tailBuffer = '';
                } else {
                    // Syntactically terminated `]]` that is not a valid PII token -> flush without waiting for 48B cap.
                    $output .= $this->tailBuffer[0];
                    $this->tailBuffer = substr($this->tailBuffer, 1);
                    while ($this->tailBuffer !== '' && ! $this->couldBeTokenPrefix($this->tailBuffer)) {
                        $output .= $this->tailBuffer[0];
                        $this->tailBuffer = substr($this->tailBuffer, 1);
                    }
                }
            }
        }

        return $output;
    }

    /**
     * Alias for `feed()` matching stream pipeline conventions.
     */
    #[\NoDiscard]
    public function push(string $chunk): string
    {
        return $this->feed($chunk);
    }

    /**
     * Flushes any trailing non-token bytes left in `tailBuffer` at end-of-stream.
     */
    #[\NoDiscard]
    public function flush(): string
    {
        $remaining = $this->tailBuffer;
        $this->tailBuffer = '';

        return $remaining;
    }

    /**
     * Alias for `flush()`.
     */
    #[\NoDiscard]
    public function finish(): string
    {
        return $this->flush();
    }

    public function bufferedBytes(): int
    {
        return strlen($this->tailBuffer);
    }

    /**
     * @return array{resolved: int, failed_closed: int, buffered_bytes: int}
     */
    public function stats(): array
    {
        return [
            'resolved' => $this->tokensResolved,
            'failed_closed' => $this->tokensFailedClosed,
            'buffered_bytes' => strlen($this->tailBuffer),
        ];
    }

    public function reset(): void
    {
        $this->tailBuffer = '';
        $this->tokensResolved = 0;
        $this->tokensFailedClosed = 0;
    }

    private function couldBeTokenPrefix(string $buffer): bool
    {
        $len = strlen($buffer);
        if ($len === 0 || $len > self::MAX_TOKEN_BYTES) {
            return false;
        }

        if ($len <= strlen(self::TOKEN_PREFIX)) {
            return str_starts_with(self::TOKEN_PREFIX, $buffer);
        }

        if (! str_starts_with($buffer, self::TOKEN_PREFIX)) {
            return false;
        }

        return preg_match(self::PARTIAL_TOKEN_REGEX, $buffer) === 1;
    }
}
