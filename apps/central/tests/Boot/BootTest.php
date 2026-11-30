<?php

declare(strict_types=1);

namespace FlexCrm\Tests\ControlPlane;

use PHPUnit\Framework\TestCase;
use FlexCrm\Gate\Tests\BootAssertions;

require_once dirname(__DIR__, 4).'/tools/tests/Gate/CellAssertions.php';

final class BootTest extends TestCase
{
    use BootAssertions;

    private const CELL_PATH = __DIR__.'/../..';
}
