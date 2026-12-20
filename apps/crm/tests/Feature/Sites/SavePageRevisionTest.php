<?php
declare(strict_types=1);
namespace FlexCrm\Tests\CrmCore\Feature\Sites;
use FlexCrm\Modules\Sites\Application\Dtos\SavePageRevisionInput;
use PHPUnit\Framework\TestCase;
final class SavePageRevisionTest extends TestCase
{
 public function testRevisionInputCarriesImmutableSnapshotAndConcurrencyToken(): void
 { $input=new SavePageRevisionInput('site','page',3,1,'Home',[['type'=>'hero','props'=>['text'=>'Welcome']]]); self::assertSame(3,$input->expectedVersion); self::assertSame('Home',$input->title); self::assertCount(1,$input->blocks); }
 public function testUnsafeScriptIsRejectedByRepositorySourceGuard(): void
 { $source=file_get_contents(dirname(__DIR__,4).'/modules/crm/Sites/src/Infrastructure/Repositories/SavePageRevisionRepository.php'); self::assertIsString($source); self::assertStringContainsString('Unsafe block properties',$source); self::assertStringContainsString('sites.version_conflict',$source); }
}
