<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Tasks;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Tests\CrmCore\Feature\Projects\ProjectHttpTestCase;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__).'/Projects/ProjectWorkspaceTest.php';

#[Group('pg-integration')]
final class ProjectProjectionTest extends ProjectHttpTestCase
{
    public function test_projection_and_recovery_follow_only_the_canonical_id(): void
    {
        $id = $this->createProject()['id'];
        $projection = $this->admin->table('tasks.projects')->where('company_id', $this->activeCompany);
        self::assertSame($id, (clone $projection)->value('id'));
        (clone $projection)->where('id', $id)->delete();
        $row = self::json($this->accessRequest('GET', self::PATH.'/'.$id), 200)['data'];
        self::assertSame($id, $row['id']);
        self::assertSame($id, (clone $projection)->value('id'));
        $other = UuidV7::generate();
        $this->admin->table('tasks.projects')->insert(['id' => $other, 'company_id' => $this->activeCompany, 'code' => 'OTHER', 'name' => 'Workspace']);
        self::json($this->accessRequest('GET', self::PATH.'/'.$other), 404);
        self::assertSame([$id], array_column(self::json($this->accessRequest('GET', self::PATH), 200)['data'], 'id'));
    }
}
