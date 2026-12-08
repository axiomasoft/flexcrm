<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\Operations\BoundarySchemaPolicy;
use FlexChassis\Runtime\Operations\RecursiveBoundarySchemaValidator;
use FlexChassis\Runtime\Operations\SchemaCompiler;
use FlexCrm\Sdk\ValueObjects\MoneyString;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

if (is_file(dirname(__DIR__, 4).'/vendor/autoload.php')) {
    require_once dirname(__DIR__, 4).'/vendor/autoload.php';
}

enum SamplePriorityEnum: string
{
    case LOW = 'low';
    case HIGH = 'high';
}

final readonly class SampleAddressDto
{
    public function __construct(
        public string $city,
        public string $postalCode,
    ) {}
}

final readonly class SampleMoneyCodeVo
{
    public function __construct(
        public string $value,
    ) {}
}

final readonly class ValidCreateSiteInputDto
{
    /**
     * @param list<string> $tags
     * @param float $latitude x-non-monetary: true
     */
    public function __construct(
        public UuidV7 $siteId,
        public SamplePriorityEnum $priority,
        public MoneyString $budget,
        public SampleMoneyCodeVo $tariffCode,
        public SampleAddressDto $address,
        public array $tags,
        public float $latitude,
        public ?string $notes = null,
    ) {}
}

final readonly class RootForbiddenCompanyInputDto
{
    public function __construct(
        public string $title,
        public string $company_id,
    ) {}
}

final readonly class CleanVariantADto
{
    public function __construct(
        public string $kind,
    ) {}
}

final readonly class LeakyVariantBDto
{
    public function __construct(
        public string $actor_user_id,
    ) {}
}

final readonly class NestedLineWithUnionDto
{
    public function __construct(
        public CleanVariantADto|LeakyVariantBDto $variant,
    ) {}
}

final readonly class OuterBatchWithLeakyUnionInputDto
{
    /**
     * @param list<NestedLineWithUnionDto> $items
     */
    public function __construct(
        public array $items,
    ) {}
}

final readonly class UnmarkedFloatAmountInputDto
{
    public function __construct(
        public float $amount,
    ) {}
}

final readonly class ExplicitlyFalseNonMonetaryFloatInputDto
{
    /**
     * @param float $amount x-non-monetary: false
     */
    public function __construct(
        public float $amount,
    ) {}
}

final readonly class ExplicitlyFalsePropertyDocFloatInputDto
{
    /** @var float x-non-monetary: false */
    public float $ratio;

    public function __construct(float $ratio)
    {
        $this->ratio = $ratio;
    }
}

final readonly class OverlappingUnionDto
{
    /**
     * @param int|float $metric x-non-monetary: true
     * @param list<int|float> $series x-non-monetary: true
     */
    public function __construct(
        public int|float $metric,
        public array $series,
    ) {}
}

final readonly class CollidingDetailNamesDto
{
    public function __construct(
        public \One\Detail $one,
        public \Two_Detail $flat,
        public \Two\Detail $two,
    ) {}
}

final class MutableInvalidDto
{
    public function __construct(
        public string $name,
    ) {}
}

final class SchemaCompilerBoundaryGuardTest extends TestCase
{
    private BoundarySchemaPolicy $productPolicy;

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(MoneyString::class)) {
            require_once dirname(__DIR__, 3).'/sdk/src/ValueObjects/MoneyString.php';
            require_once dirname(__DIR__, 3).'/sdk/src/ValueObjects/UuidV7.php';
        }

        $this->productPolicy = new BoundarySchemaPolicy(
            forbiddenFieldNames: [
                'tenant_id',
                'account_id',
                'company_id',
                'active_company_id',
                'actor_id',
                'actor_user_id',
                'active_role_id',
                'scope',
                'grants',
                'policy_epoch',
                'incarnation',
            ],
        );
    }

    public function testCompilesCleanReadonlyDtoWithNestedDtoBackedEnumMoneyStringListAndMarkedFloat(): void
    {
        $compiler = new SchemaCompiler();
        $schema = $compiler->compileDtoClass(ValidCreateSiteInputDto::class, $this->productPolicy, true);

        self::assertSame('https://json-schema.org/draft/2020-12/schema', $schema['$schema']);
        self::assertSame('object', $schema['type']);
        self::assertFalse($schema['additionalProperties']);
        self::assertSame(
            ['siteId', 'priority', 'budget', 'tariffCode', 'address', 'tags', 'latitude'],
            $schema['required'],
        );

        /** @var array<string, array<string, mixed>> $props */
        $props = $schema['properties'];
        self::assertSame(['type' => 'string'], $props['siteId']);
        self::assertSame(['type' => 'string', 'enum' => ['low', 'high']], $props['priority']);
        self::assertSame(['$ref' => '#/$defs/MoneyString'], $props['budget']);
        self::assertSame(['type' => 'string'], $props['tariffCode']);
        self::assertSame(['$ref' => '#/$defs/SampleAddressDto'], $props['address']);
        self::assertSame(['type' => 'array', 'items' => ['type' => 'string']], $props['tags']);
        self::assertSame(['type' => 'number', 'x-non-monetary' => true], $props['latitude']);
        self::assertSame(['type' => ['string', 'null']], $props['notes']);

        /** @var array<string, array<string, mixed>> $defs */
        $defs = $schema['$defs'];
        self::assertArrayHasKey('SampleAddressDto', $defs);
        self::assertArrayHasKey('MoneyString', $defs);
        self::assertFalse($defs['SampleAddressDto']['additionalProperties']);
        self::assertFalse($defs['MoneyString']['additionalProperties']);
    }

    public function testRejectsDtoWithForbiddenCompanyIdAtRootWithExactJsonPointer(): void
    {
        $compiler = new SchemaCompiler();

        try {
            $_ = $compiler->compileDtoClass(RootForbiddenCompanyInputDto::class, $this->productPolicy, true);
            self::fail('Expected InvalidArgumentException for forbidden company_id in root DTO.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('#/properties/company_id', $exception->getMessage());
        }
    }

    public function testRejectsForbiddenFieldsDeepInsideItemsPropertiesOneOfAndDefs(): void
    {
        $validator = new RecursiveBoundarySchemaValidator();

        $inlineSchemaWithActor = [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'lines' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'payload' => [
                                'oneOf' => [
                                    [
                                        'type' => 'object',
                                        'additionalProperties' => false,
                                        'properties' => [
                                            'kind' => ['type' => 'string'],
                                        ],
                                    ],
                                    [
                                        'type' => 'object',
                                        'additionalProperties' => false,
                                        'properties' => [
                                            'actor_user_id' => ['type' => 'string'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        try {
            $validator->validate($inlineSchemaWithActor, $this->productPolicy, true);
            self::fail('Expected InvalidArgumentException for nested actor_user_id inside items->properties->oneOf.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString(
                '#/properties/lines/items/properties/payload/oneOf/1/properties/actor_user_id',
                $exception->getMessage(),
            );
        }

        $inlineSchemaWithEpoch = [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'entries' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'branch' => [
                                'oneOf' => [
                                    [
                                        'type' => 'object',
                                        'additionalProperties' => false,
                                        'properties' => [
                                            'policy_epoch' => ['type' => 'integer'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        try {
            $validator->validate($inlineSchemaWithEpoch, $this->productPolicy, true);
            self::fail('Expected InvalidArgumentException for nested policy_epoch inside items->properties->oneOf.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString(
                '#/properties/entries/items/properties/branch/oneOf/0/properties/policy_epoch',
                $exception->getMessage(),
            );
        }

        // Also verify DTO union compilation resolves into $defs and trips on LeakyVariantBDto::$actor_user_id
        $compiler = new SchemaCompiler();
        try {
            $_ = $compiler->compileDtoClass(OuterBatchWithLeakyUnionInputDto::class, $this->productPolicy, true);
            self::fail('Expected InvalidArgumentException when compiling DTO with forbidden field in union branch.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString(
                '#/$defs/LeakyVariantBDto/properties/actor_user_id',
                $exception->getMessage(),
            );
        }
    }

    public function testRejectsFloatPropertyWithoutNonMonetaryMarker(): void
    {
        $compiler = new SchemaCompiler();

        try {
            $_ = $compiler->compileDtoClass(UnmarkedFloatAmountInputDto::class, $this->productPolicy, true);
            self::fail('Expected InvalidArgumentException for unmarked float $amount.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('#/properties/amount', $exception->getMessage());
        }
    }

    public function testRejectsInputObjectMissingAdditionalPropertiesFalseAndMutableDto(): void
    {
        $validator = new RecursiveBoundarySchemaValidator();

        try {
            $validator->validate([
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string'],
                ],
            ], $this->productPolicy, true);
            self::fail('Expected InvalidArgumentException when additionalProperties: false is omitted on input.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('additionalProperties: false', $exception->getMessage());
            self::assertStringContainsString('#', $exception->getMessage());
        }

        $compiler = new SchemaCompiler();
        $this->expectException(InvalidArgumentException::class);
        $_ = $compiler->compileDtoClass(MutableInvalidDto::class, $this->productPolicy, true);
    }

    public function testRejectsExplicitlyFalseNonMonetaryAnnotation(): void
    {
        $compiler = new SchemaCompiler();

        foreach ([
            ExplicitlyFalseNonMonetaryFloatInputDto::class => '#/properties/amount',
            ExplicitlyFalsePropertyDocFloatInputDto::class => '#/properties/ratio',
        ] as $dtoClass => $expectedPointer) {
            try {
                $_ = $compiler->compileDtoClass($dtoClass, $this->productPolicy, true);
                self::fail('Expected InvalidArgumentException when x-non-monetary: false is specified on '.$dtoClass);
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString($expectedPointer, $exception->getMessage());
            }
        }
    }

    public function testAllocatesDistinctDefKeysForCollidingFlatAndNamespacedClasses(): void
    {
        require_once __DIR__.'/Fixtures/NamespacedDetailFixtures.php';

        $compiler = new SchemaCompiler();
        $schema = $compiler->compileDtoClass(CollidingDetailNamesDto::class, $this->productPolicy, true);

        /** @var array<string, array<string, mixed>> $props */
        $props = $schema['properties'];
        /** @var array<string, array<string, mixed>> $defs */
        $defs = $schema['$defs'];

        $oneRef = $props['one']['$ref'] ?? '';
        $flatRef = $props['flat']['$ref'] ?? '';
        $twoRef = $props['two']['$ref'] ?? '';

        self::assertCount(3, array_unique([$oneRef, $flatRef, $twoRef]));
        self::assertCount(3, $defs);

        $oneKey = substr($oneRef, strlen('#/$defs/'));
        $flatKey = substr($flatRef, strlen('#/$defs/'));
        $twoKey = substr($twoRef, strlen('#/$defs/'));

        self::assertArrayHasKey('oneField', $defs[$oneKey]['properties']);
        self::assertArrayHasKey('flatField', $defs[$flatKey]['properties']);
        self::assertArrayHasKey('twoField', $defs[$twoKey]['properties']);
    }

    public function testPhpDocListsUseTheImportsOfTheDeclaringNamespace(): void
    {
        $namespace = 'SchemaImports'.bin2hex(random_bytes(8));
        $file = sys_get_temp_dir().'/'.$namespace.'.php';
        $source = <<<'PHP'
            <?php
            namespace SchemaImports\Source {
                use FlexChassis\Runtime\Tests\{SampleAddressDto as Entry, function lookup as Entry};

                readonly class Batch {
                    /** @param list<Entry> $rows */
                    public function __construct(public array $rows) {}
                }
            }
            namespace SchemaImports\Consumer {
                use FlexChassis\Runtime\Tests\SampleMoneyCodeVo as Entry;

                final readonly class InheritedBatch extends \SchemaImports\Source\Batch {}

                final readonly class Batch {
                    /**
                     * @param list<entry> $rows
                     * @param list<namespace\InheritedBatch> $nested
                     */
                    public function __construct(public array $rows, public array $nested) {}
                }
            }
            PHP;
        try {
            file_put_contents($file, str_replace('SchemaImports', $namespace, $source));
            require $file;

            $compiler = new SchemaCompiler();
            $sourceSchema = $compiler->compileDtoClass($namespace.'\Source\Batch', $this->productPolicy);
            self::assertSame(['$ref' => '#/$defs/SampleAddressDto'], $sourceSchema['properties']['rows']['items']);

            $inheritedSchema = $compiler->compileDtoClass($namespace.'\Consumer\InheritedBatch', $this->productPolicy);
            self::assertSame($sourceSchema, $inheritedSchema);

            $consumerSchema = $compiler->compileDtoClass($namespace.'\Consumer\Batch', $this->productPolicy);
            self::assertSame(['type' => 'string'], $consumerSchema['properties']['rows']['items']);
            self::assertSame(['$ref' => '#/$defs/InheritedBatch'], $consumerSchema['properties']['nested']['items']);
        } finally {
            unlink($file);
        }
    }

    public function testCompilesOverlappingIntFloatUnionsWithAnyOf(): void
    {
        $compiler = new SchemaCompiler();
        $schema = $compiler->compileDtoClass(OverlappingUnionDto::class, $this->productPolicy, true);

        /** @var array<string, array<string, mixed>> $props */
        $props = $schema['properties'];

        self::assertArrayHasKey('anyOf', $props['metric']);
        self::assertArrayNotHasKey('oneOf', $props['metric']);
        self::assertSame(
            [
                ['type' => 'integer'],
                ['type' => 'number', 'x-non-monetary' => true],
            ],
            $props['metric']['anyOf'],
        );

        self::assertSame('array', $props['series']['type']);
        self::assertArrayHasKey('anyOf', $props['series']['items']);
        self::assertArrayNotHasKey('oneOf', $props['series']['items']);
    }
}
