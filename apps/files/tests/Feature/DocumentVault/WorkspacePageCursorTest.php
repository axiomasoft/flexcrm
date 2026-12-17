<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentVault;

require_once __DIR__.'/WorkspaceDriveIsolationTest.php';

final class WorkspacePageCursorTest extends WorkspaceDriveCase
{
    public function testContinuationRequiresTheSameLiveAuthorityAndQuery(): void
    {
        $this->withWorkspace(function (): void {
            [$first] = $this->drive('workspace-marker-company', 'company', 'org_company', $this->company);
            [$second, $root] = $this->drive('workspace-marker-department', 'department', 'org_department', $this->department);
            $ids = [$first, $second];
            sort($ids, SORT_STRING);
            $page = $this->page($this->getPage());
            self::assertSame([$ids[0]], array_column($page['data'], 'id'));
            $cursor = $page['meta']['next_cursor'];
            self::assertIsString($cursor);
            self::assertLessThanOrEqual(2048, strlen($cursor));
            self::assertStringNotContainsString($ids[0], $cursor);
            $next = 'per_page=1&cursor='.$cursor;
            $last = $this->page($this->getPage($next));
            self::assertSame([$ids[1]], array_column($last['data'], 'id'));
            self::assertNull($last['meta']['next_cursor']);

            $legacy = rtrim(strtr(base64_encode(json_encode(['k' => $ids[0]], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
            foreach (['cursor='.$legacy, 'cursor=', 'cursor=X'.$cursor, 'per_page=2&cursor='.$cursor,
                $next.'&sort=name', $next.'&filter=company', $next.'&descending=1', $next.'&per_page=1', $next.'&cursor='.$cursor] as $query) {
                $this->page($this->getPage($query), 422);
            }
            $this->page($this->getPage($next, $this->fixture['role'], $this->parent), 422);

            $other = $this->admin->table('org.company_members')->where('company_id', $this->company)
                ->where('user_id', '<>', $this->actor)->value('user_id');
            $this->admin->table('access.user_role_assignments')->insert([
                'company_id' => $this->company, 'principal_id' => $other, 'principal_type' => 'user', 'role_id' => $this->role,
            ]);
            $this->admin->table('files.ref_org_users')->insert(['company_id' => $this->company, 'id' => $other, 'synced_at' => now()]);
            $assertion = $this->assertion($other, 1);
            self::assertSame([], $this->page($this->getPage(assertion: $assertion))['data']);
            $this->page($this->getPage($next, assertion: $assertion), 422);

            $members = $this->admin->table('files.ref_org_members')->where('company_id', $this->company)->where('user_id', $this->actor);
            self::assertSame(1, $members->update(['is_active' => false]));
            $this->page($this->getPage($next), 422);
            self::assertSame(1, $members->update(['is_active' => true]));

            $this->switchRole($this->secondRole);
            $this->page($this->getPage($next, $this->role), 403);
            $this->page($this->getPage($next, $this->secondRole), 422);
            $fresh = $this->page($this->getPage(role: $this->secondRole));
            self::assertSame([$ids[0]], array_column($fresh['data'], 'id'));
            $this->switchRole($this->role);
            $this->page($this->getPage($next), 422);

            $continuation = $this->page($this->getPage())['meta']['next_cursor'];
            self::assertIsString($continuation);
            self::assertSame(1, $this->admin->table('files.v_node_grants')->where('node_id', $root)->delete());
            $this->page($this->getPage('per_page=1&cursor='.$continuation), 422);
            $fresh = $this->page($this->getPage());
            self::assertSame([$first], array_column($fresh['data'], 'id'));
            self::assertNull($fresh['meta']['next_cursor']);
            $this->page($this->getPage(mode: 'session'), 403);
        });
    }
}
