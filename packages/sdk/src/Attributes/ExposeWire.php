<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Exposes an operation on the signed inter-cell Wire RPC surface
 * (`POST /internal/v1/<domain>/<resource>/<kebab-action>`, `CF-10`) with deadline budgets (`CF-14`).
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ExposeWire
{
    /**
     * Canonical macro-cell issuers. The retired `comms` cell is hard-banned.
     */
    public const array ALLOWED_CALLER_CELLS = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];

    public const int MIN_CALLER_BUDGET_MS = 201;

    public const int MIN_RECEIVER_BUDGET_MS = 151;

    private const string PATH_PATTERN = '/^\/internal\/v1\/[a-z0-9-]+\/[a-z0-9-]+\/[a-z0-9{}_-]+$/D';

    /**
     * @param list<string> $allowedCallers
     *
     * @throws InvalidArgumentException when the exposure violates the Wire contract
     */
    public function __construct(
        public string $path,
        public array $allowedCallers,
        public bool $mutation = true,
        public HttpMethod $method = HttpMethod::POST,
        public int $minCallerBudgetMs = self::MIN_CALLER_BUDGET_MS,
        public int $minReceiverBudgetMs = self::MIN_RECEIVER_BUDGET_MS,
    ) {
        if (str_contains($path, '/operations/invoke')) {
            throw new InvalidArgumentException('ExposeWire must not use a blind /operations/invoke endpoint.');
        }

        if (preg_match(self::PATH_PATTERN, $path) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'ExposeWire path "%s" must match /internal/v1/<domain>/<resource>/<kebab-action>.',
                $path,
            ));
        }

        self::assertCallerCells($allowedCallers);

        if ($minCallerBudgetMs < self::MIN_CALLER_BUDGET_MS) {
            throw new InvalidArgumentException(sprintf(
                'ExposeWire minCallerBudgetMs must be >= %d.',
                self::MIN_CALLER_BUDGET_MS,
            ));
        }

        if ($minReceiverBudgetMs < self::MIN_RECEIVER_BUDGET_MS) {
            throw new InvalidArgumentException(sprintf(
                'ExposeWire minReceiverBudgetMs must be >= %d.',
                self::MIN_RECEIVER_BUDGET_MS,
            ));
        }

        if ($minCallerBudgetMs <= $minReceiverBudgetMs) {
            throw new InvalidArgumentException('ExposeWire minCallerBudgetMs must be strictly greater than minReceiverBudgetMs.');
        }
    }

    #[\NoDiscard]
    public function allowsCaller(string $cell): bool
    {
        return in_array($cell, $this->allowedCallers, true);
    }

    /**
     * @param array<mixed> $cells
     */
    private static function assertCallerCells(array $cells): void
    {
        if ($cells === [] || ! array_is_list($cells)) {
            throw new InvalidArgumentException('ExposeWire allowedCallers must be a non-empty list.');
        }

        $seen = [];
        foreach ($cells as $cell) {
            if (! is_string($cell)) {
                throw new InvalidArgumentException('ExposeWire allowedCallers must contain only strings.');
            }

            if ($cell === 'comms') {
                throw new InvalidArgumentException('ExposeWire caller cell "comms" is retired; use "messenger" or "feed".');
            }

            if (! in_array($cell, self::ALLOWED_CALLER_CELLS, true)) {
                throw new InvalidArgumentException(sprintf('ExposeWire caller cell "%s" is not a canonical cell.', $cell));
            }

            if (isset($seen[$cell])) {
                throw new InvalidArgumentException(sprintf('ExposeWire caller cell "%s" is listed twice.', $cell));
            }

            $seen[$cell] = true;
        }
    }
}
