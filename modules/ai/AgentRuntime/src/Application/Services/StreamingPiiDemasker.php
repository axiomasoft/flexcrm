<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use Closure;

final class StreamingPiiDemasker
{
    private const PREFIX = '[[PII:';
    private const MAX_BYTES = 48;
    private string $pending = '';

    /** @param Closure(string, string, ?string): ?string $resolve */
    public function __construct(private readonly Closure $resolve) {}

    public function push(string $chunk): string
    {
        $output = '';
        for ($index = 0, $length = strlen($chunk); $index < $length; $index++) {
            $this->pending .= $chunk[$index];
            while ($this->pending !== '' && !$this->couldBeToken()) {
                $output .= $this->pending[0];
                $this->pending = substr($this->pending, 1);
            }
            if (str_ends_with($this->pending, ']]')
                && preg_match(PiiMaskingGateway::TOKEN.'D', $this->pending, $match) === 1
                && $match[0] === $this->pending) {
                $output .= ($this->resolve)($match[1], $match[2], $match[3] ?? null) ?? '[PII unavailable]';
                $this->pending = '';
            }
        }

        return $output;
    }

    public function finish(): string
    {
        $pending = $this->pending;
        $this->pending = '';

        return $pending;
    }

    private function couldBeToken(): bool
    {
        return str_starts_with(self::PREFIX, $this->pending)
            || (str_starts_with($this->pending, self::PREFIX) && strlen($this->pending) <= self::MAX_BYTES
                && preg_match('/\A\[\[PII:[A-Z_]{0,16}(?::[a-z]?[0-9]{0,6}(?::[a-z]{0,5})?)?\]?(?:\])?\z/', $this->pending));
    }
}
