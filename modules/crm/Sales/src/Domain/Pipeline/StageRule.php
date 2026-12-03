<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Pipeline;

use InvalidArgumentException;

final class StageRule
{
    public const FORECAST_CATEGORIES = ['pipeline', 'best_case', 'commit', 'closed_won', 'omitted'];

    /** @param array<string, mixed> $fields */
    public static function assertValid(array $fields): void
    {
        if (isset($fields['default_forecast_category'])
            && !in_array($fields['default_forecast_category'], self::FORECAST_CATEGORIES, true)) {
            throw new InvalidArgumentException('Invalid stage forecast category.');
        }

        $semantics = $fields['semantics'] ?? null;
        if ($semantics === 'won') {
            if (($fields['win_probability'] ?? 100) !== 100
                || ($fields['default_forecast_category'] ?? 'closed_won') !== 'closed_won') {
                throw new InvalidArgumentException('Won stage requires 100% probability and closed_won forecast.');
            }
        } elseif ($semantics === 'lost') {
            if (($fields['win_probability'] ?? 0) !== 0
                || ($fields['default_forecast_category'] ?? 'omitted') !== 'omitted') {
                throw new InvalidArgumentException('Lost stage requires 0% probability and omitted forecast.');
            }
        }
    }
}
