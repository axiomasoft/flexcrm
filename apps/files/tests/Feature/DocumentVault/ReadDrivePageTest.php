<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentVault;

use FlexChassis\Kernel\Identifiers\UuidV7;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__.'/WorkspaceDriveIsolationTest.php';

final class ReadDrivePageTest extends WorkspaceDriveCase
{
    public function testServerSearchAndRoleBoundCursorAcrossTenThousandNodes(): void
    {
        $this->withWorkspace(function (): void {
            [$drive, $root] = $this->drive('Company', 'company', 'org_company', $this->company);
            $this->admin->statement(<<<'SQL'
                INSERT INTO files.v_nodes(id, tenant_id, drive_id, parent_id, profile, kind, name, name_key)
                SELECT uuidv7(), ?, ?, ?, 'company', 'folder', 'entry-' || lpad(i::text, 5, '0'), 'entry-' || lpad(i::text, 5, '0')
                FROM generate_series(1, 10000) AS i
                SQL, [$this->company, $drive, $root]);
            $this->admin->table('files.v_nodes')->insert([
                'id' => UuidV7::generate(), 'tenant_id' => $this->company, 'drive_id' => $drive, 'parent_id' => $root,
                'profile' => 'company', 'kind' => 'folder', 'name' => 'hidden-entry', 'name_key' => 'hidden-entry', 'inherit_grants' => false,
            ]);
            $path = '/api/v1/files/drive-page?driveId='.$drive;
            $first = $this->body($this->surface($path.'&limit=1'));
            self::assertSame('entry-00001', $first['items'][0]['name']);
            self::assertSame(10000, $first['total']);
            self::assertNotEmpty($first['nextCursor']);
            self::assertSame([['id' => $root, 'name' => 'Company']], $first['breadcrumbs']);
            $second = $this->body($this->surface($path.'&limit=1&cursor='.$first['nextCursor']));
            self::assertSame('entry-00002', $second['items'][0]['name']);
            $found = $this->body($this->surface($path.'&q=entry-10000&limit=1'));
            self::assertSame(1, $found['total']);
            self::assertSame('entry-10000', $found['items'][0]['name']);
            self::assertNull($found['nextCursor']);
            self::assertSame([], $this->body($this->surface($path.'&q=hidden-entry'))['items']);
            $canonical = $this->page($this->surface('/api/vaulter/v1/drives/'.$drive.'/search?q=entry-10000&per_page=1'));
            self::assertSame('entry-10000', $canonical['data'][0]['name']);
            $searchPage = $this->body($this->surface($path.'&q=entry-&limit=1'));
            $old = $this->page($this->surface('/api/vaulter/v1/drives/'.$drive.'/nodes?per_page=1'));
            $this->switchRole($this->secondRole);
            self::assertSame(422, $this->surface($path.'&limit=1&cursor='.$first['nextCursor'], role: $this->secondRole)->getStatusCode());
            self::assertSame(422, $this->surface($path.'&q=entry-&limit=1&cursor='.$searchPage['nextCursor'], role: $this->secondRole)->getStatusCode());
            self::assertSame(422, $this->surface('/api/vaulter/v1/drives/'.$drive.'/nodes?per_page=1&cursor='.$old['meta']['next_cursor'], role: $this->secondRole)->getStatusCode());
            self::assertSame('entry-00001', $this->body($this->surface($path.'&limit=1', role: $this->secondRole))['items'][0]['name']);
        });
    }

    public function testContendedDriveReadIsRetryableAndRevocationStillDenies(): void
    {
        $this->withWorkspace(function (): void {
            [$drive, $root] = $this->drive('Contended company', 'company', 'org_company', $this->company);
            $node = UuidV7::generate();
            $this->admin->table('files.v_nodes')->insert([
                'id' => $node, 'tenant_id' => $this->company, 'drive_id' => $drive, 'parent_id' => $root,
                'profile' => 'company', 'kind' => 'folder', 'name' => 'private-contended-entry', 'name_key' => 'private-contended-entry',
            ]);
            $path = '/api/v1/files/drive-page?driveId='.$drive;
            $before = $this->body($this->surface($path));
            self::assertSame($node, $before['items'][0]['id']);
            $config = $this->admin->getConfig();
            $lock = new \PDO('pgsql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'],
                $config['username'], $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $lock->beginTransaction();
            try {
                $query = $lock->prepare('SELECT id FROM files.v_drives WHERE tenant_id = ? AND id = ? FOR UPDATE NOWAIT');
                $query->execute([$this->company, $drive]);
                self::assertSame($drive, $query->fetchColumn());
                $busy = $this->surface($path);
                self::assertSame(503, $busy->getStatusCode(), $busy->getContent());
                self::assertSame('1', $busy->headers->get('Retry-After'));
                self::assertStringNotContainsString($node, $busy->getContent());
                self::assertStringNotContainsString('private-contended-entry', $busy->getContent());
                self::assertStringNotContainsString('"items"', $busy->getContent());
            } finally {
                $lock->rollBack();
            }
            self::assertSame($before, $this->body($this->surface($path)));
            $this->admin->table('files.v_node_grants')->where('node_id', $root)->delete();
            $denied = $this->surface($path);
            self::assertContains($denied->getStatusCode(), [403, 404]);
            self::assertStringNotContainsString($node, $denied->getContent());
            self::assertStringNotContainsString('private-contended-entry', $denied->getContent());
        });
    }

    private function body(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $page = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['breadcrumbs', 'items', 'nextCursor', 'total'], array_keys($page));

        return $page;
    }
}
