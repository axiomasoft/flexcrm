<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests\EditorPro;

use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\EditorProTables;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\FilesReviewSchema;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Providers\EditorProServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use Vaulter\Configuration\IdsOptions;
use Vaulter\EditorPro\Review\Schema\ReviewSchema;

final class FilesReviewSchemaTest extends TestCase
{
    public function testVaulterReadinessUsesTheFilesReviewTableInventory(): void
    {
        $previous = Container::getInstance();
        try {
            $app = new Application(dirname(__DIR__, 6).'/apps/files');
            $app->instance('config', new Repository());
            $app->instance(IdsOptions::class, IdsOptions::fromArray(['strategy' => 'uuid7', 'host_keys' => 'uuid']));
            (new EditorProServiceProvider($app))->register();
            $schema = $app->make(ReviewSchema::class);

            self::assertInstanceOf(FilesReviewSchema::class, $schema);
            $expected = array_values(array_diff(array_keys(EditorProTables::PARENTS), [
                'v_document_exchange_jobs', 'v_document_sections',
            ]));
            self::assertSame($expected, array_map(static fn (string $table): string => 'v_'.$table, $schema->entities()));
            self::assertSame($schema->entities(), array_values(array_unique(array_column($schema->keyColumns(), 'table'))));
        } finally {
            Container::setInstance($previous);
        }
    }
}
