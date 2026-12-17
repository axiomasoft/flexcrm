<?php

declare(strict_types=1);

// Контрольная форма примера. Рабочий codec DocumentVault проходит тот же набор.
function isCanvasCoordinate(mixed $value): bool
{
    return (is_int($value) || is_float($value))
        && is_finite((float) $value)
        && floor((float) $value) === (float) $value
        && abs($value) <= 10_000;
}

function canonicalCanvas(mixed $snapshot): string
{
    if (!$snapshot instanceof stdClass
        || array_keys(get_object_vars($snapshot)) !== ['rectangles']
        || !$snapshot->rectangles instanceof stdClass
    ) {
        throw new InvalidArgumentException('Invalid canvas snapshot');
    }

    $rectangles = get_object_vars($snapshot->rectangles);
    if (count($rectangles) > 2000) {
        throw new InvalidArgumentException('Rectangle limit exceeded');
    }

    ksort($rectangles, SORT_STRING);
    foreach ($rectangles as $id => $point) {
        if (preg_match('/^fig-[a-z0-9][a-z0-9-]{0,59}$/D', (string) $id) !== 1
            || !$point instanceof stdClass
            || count(get_object_vars($point)) !== 2
            || !isCanvasCoordinate($point->x ?? null) || !isCanvasCoordinate($point->y ?? null)
        ) {
            throw new InvalidArgumentException('Invalid rectangle');
        }

        $rectangles[$id] = ['x' => (int) $point->x, 'y' => (int) $point->y];
    }

    // Ключи ASCII, числа целые. Явное преобразование сохраняет форму {} при пустой сцене.
    return json_encode(['rectangles' => (object) $rectangles], JSON_THROW_ON_ERROR);
}

$cases = json_decode(file_get_contents(__DIR__.'/canvas-golden.json'), false, 512, JSON_THROW_ON_ERROR);
$hashes = [];
foreach ($cases->valid as $case) {
    $json = canonicalCanvas($case->snapshot);
    if ($json !== $case->canonical) {
        throw new RuntimeException("Golden output mismatch: {$case->name}");
    }
    $hashes[$case->name] = hash('sha256', $json);
}

foreach ($cases->invalid as $case) {
    try {
        canonicalCanvas($case->snapshot);
    } catch (InvalidArgumentException) {
        continue;
    }
    throw new RuntimeException("Golden input accepted: {$case->name}");
}

echo json_encode($hashes, JSON_THROW_ON_ERROR), PHP_EOL;
