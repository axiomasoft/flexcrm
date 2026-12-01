<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro;

use InvalidArgumentException;
use Vaulter\EditorPro\Review\Schema\ReviewSchema;
use Vaulter\Schema\ModuleSchema;
use Vaulter\Schema\ValueObjects\KeyColumnExpectation;

final readonly class FilesReviewSchema implements ModuleSchema
{
    private const array ENTITIES = [
        'document_revision_pins',
        'document_comment_anchors',
        'document_suggestions',
        'document_comment_states',
    ];

    public function __construct(private ReviewSchema $schema) {}

    public function entities(): array
    {
        return self::ENTITIES;
    }

    public function keyColumns(): array
    {
        return array_values(array_filter($this->schema->keyColumns(),
            static fn (KeyColumnExpectation $key): bool => in_array($key->table, self::ENTITIES, true)));
    }

    public function create(string $entity): void
    {
        $this->assertOwned($entity);
        $this->schema->create($entity);
    }

    public function drop(string $entity): void
    {
        $this->assertOwned($entity);
        $this->schema->drop($entity);
    }

    private function assertOwned(string $entity): void
    {
        if (!in_array($entity, self::ENTITIES, true)) {
            throw new InvalidArgumentException('Files does not own this Editor Pro review entity.');
        }
    }
}
