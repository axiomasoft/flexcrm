<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Counterparty;

use InvalidArgumentException;

final readonly class FiasAddress
{
    private const LIMITS = [
        'postal_code' => 6, 'region' => 160, 'district' => 160, 'city' => 160, 'settlement' => 160,
        'street' => 160, 'house' => 32, 'building' => 32, 'unit' => 32, 'formatted' => 512,
    ];

    /** @param array<string, mixed> $data */
    public function __construct(public array $data)
    {
        if (!in_array($data['source'] ?? null, ['fias', 'gar'], true)
            || (!isset($data['fias_id']) && !isset($data['gar_id']))) {
            throw new InvalidArgumentException('A FIAS or GAR identifier is required.');
        }

        foreach ($data as $field => $value) {
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[[:cntrl:]]/u', $value) === 1) {
                throw new InvalidArgumentException('Invalid address field.');
            }
            $valid = match ($field) {
                'source' => true,
                'fias_id' => preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $value) === 1,
                'gar_id' => preg_match('/\A[1-9][0-9]{0,18}\z/', $value) === 1,
                'postal_code' => preg_match('/\A[0-9]{6}\z/', $value) === 1,
                default => isset(self::LIMITS[$field]) && trim($value) !== '' && mb_strlen($value) <= self::LIMITS[$field],
            };
            if (!$valid) {
                throw new InvalidArgumentException('Unknown or invalid FIAS/GAR address field.');
            }
        }
    }

    /** @return list<string> */
    public static function fields(): array
    {
        return ['source', 'fias_id', 'gar_id', ...array_keys(self::LIMITS)];
    }
}
