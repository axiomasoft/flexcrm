<?php

declare(strict_types=1);

namespace FlexCrm\Tests\ControlPlane;

use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Gate\Tests\ComponentAssertions;

require_once dirname(__DIR__, 4).'/tools/tests/Gate/CellAssertions.php';

final class ComponentTest extends ServiceComponentTestCase
{
    use ComponentAssertions;

    private const CELL_PATH = __DIR__.'/../..';
}
