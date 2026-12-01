<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Revocation;

use InvalidArgumentException;

final readonly class PermissionScope
{
    private const string UUID = '[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}';

    private function __construct(public string $vector, public ?string $target, public ?string $subjectType) {}

    public static function forVector(string $vector, ?string $target = null, ?string $subjectType = null): self
    {
        if ($vector === 'global' && $target === null && $subjectType === null) {
            return new self($vector, null, null);
        }
        if (!in_array($vector, ['drive', 'node', 'subject'], true) || !self::isUuid($target)
            || ($vector === 'subject') !== ($subjectType !== null)
            || ($subjectType !== null && preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $subjectType) !== 1)) {
            throw new InvalidArgumentException('Invalid collaboration permission scope.');
        }

        return new self($vector, $target, $subjectType);
    }

    public static function fromKey(string $key): self
    {
        $parts = explode(':', $key);
        return match (count($parts)) {
            1 => self::forVector($parts[0]),
            2 => self::forVector($parts[0], $parts[1]),
            3 => self::forVector($parts[0], $parts[2], $parts[1]),
            default => throw new InvalidArgumentException('Invalid collaboration permission key.'),
        };
    }

    public static function isUuid(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A'.self::UUID.'\z/', $id) === 1;
    }

    public function key(): string
    {
        return match ($this->vector) {
            'global' => 'global',
            'subject' => 'subject:'.$this->subjectType.':'.$this->target,
            default => $this->vector.':'.$this->target,
        };
    }
}
