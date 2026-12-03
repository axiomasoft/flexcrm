<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Sales\Application\Request\Services\ConversionInput;
use FlexChassis\Kernel\Problem\DomainProblem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

final class ConversionInputTest extends TestCase
{
    public function testSemanticallyEqualBodiesShareCanonicalRepresentation(): void
    {
        $jcs = new JcsCanonicalizer();
        $first = ConversionInput::parse('command', '{"version":1,"title":"Intake"}', $jcs);
        $second = ConversionInput::parse('command', '{ "title":"Intake", "version":1 }', $jcs);
        $different = ConversionInput::parse('command', '{"version":1,"title":"Other"}', $jcs);
        self::assertSame($first->canonical, $second->canonical);
        self::assertNotSame($first->canonical, $different->canonical);
    }

    #[DataProvider('badInputs')]
    public function testRejectsAmbiguousInput(string $raw): void
    {
        $this->expectException(DomainProblem::class);
        ConversionInput::parse('command', $raw, new JcsCanonicalizer());
    }

    public static function badInputs(): iterable
    {
        yield ['{"version":1,"version":2}'];
        yield ['{"version":1.01}'];
        yield ['{"version":1,"status":"converted"}'];
        yield ['{"version":1,"contact_id":"invalid"}'];
    }
}
