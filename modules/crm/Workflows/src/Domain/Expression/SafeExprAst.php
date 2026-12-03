<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Expression;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;

final readonly class SafeExprAst
{
    private const array ARITY = [
        'and' => 2, 'or' => 2, 'not' => 1, 'eq' => 2, 'neq' => 2, 'gt' => 2, 'gte' => 2,
        'lt' => 2, 'lte' => 2, 'in' => 2, 'not_in' => 2, 'is_null' => 1,
        'is_not_null' => 1, 'starts_with' => 2, 'contains' => 2,
    ];

    private function __construct(public array $node, public string $type) {}

    /** @param array<string,string>|null $variables Names and types from a trusted field schema. */
    public static function parse(mixed $syntax, ?array $variables = null): self
    {
        $count = 0;
        $ast = self::visit($syntax, $variables, 1, $count);
        self::requires($ast->type, ['bool']);

        return $ast;
    }

    private static function visit(mixed $node, ?array $variables, int $depth, int &$count): self
    {
        if (++$count > 64 || $depth > 8 || !is_array($node)) {
            throw self::invalid();
        }
        if (count($node) === 1 && array_key_exists('money', $node)) {
            return new self($node, self::literal($node['money'], 'money'));
        }
        if (array_key_exists('value', $node) && count($node) === (isset($node['type']) ? 2 : 1)
            && ($node['type'] ?? null) !== 'money') {
            return new self($node, self::literal($node['value'], $node['type'] ?? null));
        }
        if (count($node) === 1 && is_string($path = $node['var'] ?? null)) {
            $parts = explode('.', $path);
            if (strlen($path) > 256 || count($parts) < 2 || count($parts) > 8
                || !in_array($parts[0], ['subject', 'initiator', 'context', 'approval'], true)) {
                throw self::invalid();
            }
            foreach ($parts as $part) {
                if ($part === '' || strspn($part, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_') !== strlen($part)) {
                    throw self::invalid();
                }
            }

            return new self($node, $variables === null ? 'unknown' : ($variables[$path] ?? throw self::invalid()));
        }
        $op = $node['op'] ?? null;
        $args = $node['args'] ?? null;
        if (count($node) !== 2 || !is_string($op) || !isset(self::ARITY[$op])
            || !is_array($args) || !array_is_list($args) || count($args) !== self::ARITY[$op]) {
            throw self::invalid();
        }

        $left = self::visit($args[0], $variables, $depth + 1, $count)->type;
        if (in_array($op, ['in', 'not_in'], true)) {
            $list = $args[1]['list'] ?? null;
            if (++$count > 64 || $depth >= 8 || !is_array($list) || !array_is_list($list)
                || count($args[1]) !== 1 || count($list) > 100) {
                throw self::invalid();
            }
            foreach ($list as $item) {
                [$kind] = self::listLiteral($item);
                self::comparable($left, $kind);
            }

            return new self($node, 'bool');
        }

        $right = count($args) === 2 ? self::visit($args[1], $variables, $depth + 1, $count)->type : 'unknown';
        match ($op) {
            'and', 'or', 'not' => self::pair($left, $right, ['bool']),
            'starts_with', 'contains' => self::pair($left, $right, ['string']),
            'gt', 'gte', 'lt', 'lte' => self::pair($left, $right, ['decimal', 'money']),
            'eq', 'neq' => self::comparable($left, $right),
            default => null,
        };

        return new self($node, 'bool');
    }

    /** @return array{string,mixed} */
    public static function listLiteral(mixed $item): array
    {
        if (is_array($item) && count($item) === 1 && isset($item['money'])) {
            return [self::literal($item['money'], 'money'), $item['money']];
        }
        if (is_array($item) && count($item) === 2 && ($item['type'] ?? null) === 'decimal' && isset($item['value'])) {
            return [self::literal($item['value'], 'decimal'), $item['value']];
        }

        return [self::literal($item, null), $item];
    }

    public static function literal(mixed $value, mixed $type): string
    {
        if ($type === 'money' && is_array($value) && count($value) === 2
            && is_string($value['currency'] ?? null) && strlen($value['currency']) === 3
            && strspn($value['currency'], 'ABCDEFGHIJKLMNOPQRSTUVWXYZ') === 3) {
            $minor = $value['amount_minor'] ?? null;
            if (is_string($minor) && str_contains($minor, '.')) {
                throw self::invalid();
            }
            self::decimal($minor);

            return 'money';
        }
        if ($type === 'decimal' || ($type === null && is_int($value))) {
            self::decimal($value);

            return 'decimal';
        }

        return match (true) {
            $type !== null => throw self::invalid(),
            $value === null => 'null',
            is_bool($value) => 'bool',
            is_string($value) && strlen($value) <= 256 => 'string',
            default => throw self::invalid(),
        };
    }

    public static function decimal(mixed $value): BigDecimal
    {
        if (!is_int($value) && (!is_string($value) || $value === '' || strlen($value) > 256
            || strspn($value, '-.0123456789') !== strlen($value))) {
            throw self::invalid();
        }
        try {
            return BigDecimal::of($value);
        } catch (MathException) {
            throw self::invalid();
        }
    }

    private static function pair(string $left, string $right, array $types): void
    {
        self::requires($left, $types);
        self::requires($right, $types);
        self::comparable($left, $right);
    }

    private static function requires(string $type, array $allowed): void
    {
        if ($type !== 'unknown' && !in_array($type, $allowed, true)) {
            throw self::invalid();
        }
    }

    private static function comparable(string $left, string $right): void
    {
        if ($left !== $right && !in_array('unknown', [$left, $right], true) && !in_array('null', [$left, $right], true)) {
            throw self::invalid();
        }
    }

    public static function invalid(): DomainProblem
    {
        return WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_EXPR');
    }
}
