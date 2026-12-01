<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Tests;

use FlexCrm\Modules\AgentRuntime\Application\Services\StreamingPiiDemasker;
use PHPUnit\Framework\TestCase;

final class StreamingPiiDemaskerBoundaryTest extends TestCase
{
    public function testChunkBoundariesPreserveTextAndResolveOnlyCompleteTokens(): void
    {
        $input = 'Начало [[[[PII:PERSON:p123:dat]]]] [[PII:EMAIL:p987]] '
            .'[[PII:PERSON:p123]] [[PII:PERSON:p12]] конец [[PI';
        $expected = 'Начало [[Ивану]] [PII unavailable] Иван [[PII:PERSON:p12]] конец [[PI';

        for ($width = 1; $width <= 100; $width++) {
            $lookups = [];
            $demasker = new StreamingPiiDemasker(
                static function (string $category, string $slot, ?string $case) use (&$lookups): ?string {
                    $lookups[] = [$category, $slot, $case];

                    return $slot === 'p123' ? ($case === 'dat' ? 'Ивану' : 'Иван') : null;
                },
            );
            $output = '';
            foreach (str_split($input, $width) as $chunk) {
                $output .= $demasker->push($chunk);
            }
            self::assertSame($expected, $output.$demasker->finish(), 'Byte chunk width '.$width);
            self::assertSame([
                ['PERSON', 'p123', 'dat'],
                ['EMAIL', 'p987', null],
                ['PERSON', 'p123', null],
            ], $lookups);
        }
    }
}
