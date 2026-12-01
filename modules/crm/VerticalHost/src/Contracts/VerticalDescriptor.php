<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Contracts;

final readonly class VerticalDescriptor
{
    /** @param class-string<VerticalModuleContract> $contractClass */
    public function __construct(
        public string $slug,
        public string $version,
        public string $name,
        public string $schema,
        public string $schemaSet,
        public string $slot,
        public string $restPrefix,
        public string $contractClass,
        public ?string $moduleName = null,
    ) {}

    /** @return array{default: string, heavy: string} */
    public function queues(): array
    {
        return ['default' => $this->schema.'_default', 'heavy' => $this->schema.'_heavy'];
    }
}
