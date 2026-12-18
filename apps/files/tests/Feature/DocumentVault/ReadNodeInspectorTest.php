<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentVault;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ConfirmDriveMoveInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ReadNodeInspectorInput;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;

require_once __DIR__.'/WorkspaceDriveIsolationTest.php';

final class ReadNodeInspectorTest extends WorkspaceDriveCase
{
    public function testInputRejectsRouteShadowingUnknownSectionsAndUnboundConfirmations(): void
    {
        $node = '00000000-0000-4000-8000-000000000001';
        $target = '00000000-0000-4000-8000-000000000002';
        $preview = new ConfirmDriveMoveInput($node, $target, '"s"', '"t"');
        $confirmed = new ConfirmDriveMoveInput($node, $target, '"s"', '"t"', 'sealed');
        $payload = ['targetId' => $target, 'sourceEtag' => '"s"', 'targetEtag' => '"t"'];
        $request = static function (array $body) use ($node): Request {
            $request = Request::create('/api/v1/files/nodes/'.$node.'/move-confirmed', 'POST',
                server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body, JSON_THROW_ON_ERROR));
            $route = (new Route('POST', '/api/v1/files/nodes/{node}/move-confirmed', static fn () => null))->bind($request);
            $request->setRouteResolver(static fn () => $route);

            return $request;
        };
        $confirmed->validateRequest($request($payload + ['confirmation' => 'sealed']), true);
        $preview->validateRequest($request($payload), false);
        self::assertSame(['activity'], (new ReadNodeInspectorInput($node, ['activity']))->sections);
        foreach ([
            static fn () => $preview->validateRequest($request($payload), true),
            static fn () => $preview->validateRequest($request($payload + ['node' => $target]), false),
            static fn () => $confirmed->validateRequest($request($payload + ['confirmation' => 'different']), true),
            static fn () => $confirmed->validateRequest($request($payload + ['confirmation' => 'sealed']), false),
            static fn () => new ConfirmDriveMoveInput($node, $target, '*', '"t"'),
            static fn () => new ConfirmDriveMoveInput($node, $target, '"s"', 'W/"weak"'),
            static fn () => new ReadNodeInspectorInput($node, ['secrets']),
            static fn () => new ReadNodeInspectorInput($node, ['access', 'access']),
            static fn () => new ReadNodeInspectorInput($node, ['access'], 'cursor'),
        ] as $invalid) {
            try {
                $invalid();
                self::fail('An invalid inspector request was accepted.');
            } catch (UnprocessableEntityHttpException $error) {
                self::assertSame(422, $error->getStatusCode());
            }
        }
    }

    public function testRevocationOnDestinationAncestorInvalidatesConfirmationWithoutChangingEitherEtag(): void
    {
        $this->withWorkspace(function (): void {
            [$drive, $root, $source, $ancestor, $target] = $this->hierarchy();
            $grant = UuidV7::generate();
            $this->admin->table('files.v_node_grants')->insert([
                'id' => $grant, 'tenant_id' => $this->company, 'node_id' => $ancestor, 'subject_type' => 'acc_role',
                'subject_id' => $this->secondRole, 'role_key' => 'reader', 'role_version' => 1, 'scope' => 'subtree',
            ]);
            $path = '/api/v1/files/nodes/'.$source;
            $details = $this->json($this->surface($path.'/inspector?sections[]=access&sections[]=activity'));
            self::assertSame(['inherited'], array_column($details['sections']['access'], 'kind'));
            self::assertArrayHasKey('items', $details['sections']['activity']);
            self::assertContains('move', $details['capabilities']);
            $ordinary = $this->nodeJson($this->surface('/api/vaulter/v1/nodes/'.$source))['data'];
            self::assertSame($details['node']['etag'], $ordinary['etag']);
            $targetInspector = $this->json($this->surface('/api/v1/files/nodes/'.$target.'/inspector'))['node'];
            $ordinaryTarget = $this->nodeJson($this->surface('/api/vaulter/v1/nodes/'.$target))['data'];
            self::assertSame($targetInspector['etag'], $ordinaryTarget['etag']);
            $abilitiesPath = '/api/vaulter/v1/nodes/'.$source.'/abilities';
            $abilities = $this->json($this->surface($abilitiesPath));
            self::assertSame($details['node']['abilities'], $abilities['data']['abilities']);
            self::assertNull($abilities['data']['explain']);
            $this->assertLocalAbilityDenial($abilitiesPath.'?explain=1', 'GET');
            $this->assertLocalAbilityDenial($abilitiesPath, 'POST');
            self::assertNotContains('shares', $details['capabilities']);
            $limited = json_decode($this->admin->table('access.role_permissions')->where('role_id', $this->role)
                ->where('permission_key', 'files.objects.read')->value('field_policy_json'), true, flags: JSON_THROW_ON_ERROR);
            foreach (array_keys($limited['fields']) as $field) {
                if (str_starts_with($field, 'sections.activity') || str_starts_with($field, 'revisions')) {
                    unset($limited['fields'][$field]);
                }
            }
            $this->admin->table('access.role_permissions')->where('role_id', $this->secondRole)
                ->where('permission_key', 'files.objects.read')->update(['field_policy_json' => json_encode($limited, JSON_THROW_ON_ERROR), 'fls_overrides' => '{}']);
            $this->switchRole($this->secondRole);
            $base = $this->json($this->surface($path.'/inspector', role: $this->secondRole));
            self::assertContains('properties', $base['capabilities']);
            self::assertContains('access', $base['capabilities']);
            $ordinaryReader = $this->nodeJson($this->surface('/api/vaulter/v1/nodes/'.$source, role: $this->secondRole))['data'];
            self::assertSame($base['node']['etag'], $ordinaryReader['etag']);
            foreach (['activity', 'revisions', 'move', 'copy', 'trash', 'revision_add', 'grant_add'] as $hidden) {
                self::assertNotContains($hidden, $base['capabilities']);
            }
            self::assertSame(403, $this->surface($path.'/inspector?sections[]=activity', role: $this->secondRole)->getStatusCode());
            $this->json($this->surface($path.'/inspector', role: $this->secondRole));
            $this->switchRole($this->role);
            self::assertSame(403, $this->surface($path.'/inspector?sections[]=shares')->getStatusCode());
            $share = $this->surface('/api/vaulter/v1/nodes/'.$source.'/shares', 'POST', [
                'role' => 'reader', 'audience' => 'authenticated', 'scope' => 'item', 'expires_at' => now()->addHour()->toAtomString(),
            ], key: UuidV7::generate(), inspect: static function (FilesDrivePrincipal $actor): void {
                self::assertTrue($actor->can(FilesDrivePrincipal::PUBLISH));
                self::assertFalse($actor->can(FilesDrivePrincipal::WRITE));
            });
            self::assertSame(403, $share->getStatusCode(), $share->getContent());
            self::assertFalse($this->admin->table('files.v_node_shares')->where('node_id', $source)->exists());
            $input = $this->transition($source, $target);
            $preview = $this->json($this->surface($path.'/move-preview', 'POST', $input));
            self::assertSame(1, $preview['aclChanges']['expandedSubjects']);
            self::assertNotEmpty($preview['confirmation']);
            self::assertStringNotContainsString($this->secondRole, json_encode($preview, JSON_THROW_ON_ERROR));

            $this->admin->table('files.v_node_grants')->where('id', $grant)->delete();
            self::assertSame($input, $this->transition($source, $target));
            $key = UuidV7::generate();
            $stale = $input + ['confirmation' => $preview['confirmation']];
            self::assertSame(409, $this->surface($path.'/move-confirmed', 'POST', $stale, $key)->getStatusCode());
            self::assertSame($root, $this->admin->table('files.v_nodes')->where('id', $source)->value('parent_id'));

            $fresh = $this->json($this->surface($path.'/move-preview', 'POST', $input));
            self::assertSame(0, $fresh['aclChanges']['expandedSubjects']);
            $confirmed = $input + ['confirmation' => $fresh['confirmation']];
            $moved = $this->json($this->surface($path.'/move-confirmed', 'POST', $confirmed, $key))['data'];
            self::assertSame($target, $moved['parent_id']);
            self::assertSame($source, $moved['id']);
            $repeat = $this->json($this->surface($path.'/move-confirmed', 'POST', $confirmed, $key));
            self::assertSame($moved['sequence'], $repeat['data']['sequence']);
            self::assertSame(409, $this->surface($path.'/move-confirmed', 'POST', $stale, $key)->getStatusCode());
            self::assertSame($target, $this->json($this->surface($path.'/inspector'))['node']['parent_id']);

            $this->admin->table('files.v_node_grants')->where('node_id', $root)->delete();
            foreach ([$path.'/inspector', '/api/vaulter/v1/nodes/'.$source, $abilitiesPath] as $link) {
                $closed = $this->surface($link);
                self::assertContains($closed->getStatusCode(), [403, 404]);
                self::assertStringNotContainsString('private-marker', $closed->getContent());
            }
            self::assertContains($this->surface($path.'/move-confirmed', 'POST', $confirmed, $key)->getStatusCode(), [403, 404]);
        }, uploadAuthorities: true);
    }

    public function testTreeCycleNameCollisionBothPreconditionsAndForeignTargetFailClosed(): void
    {
        $this->withWorkspace(function (): void {
            [$drive, $root, $source, $ancestor, $target] = $this->hierarchy();
            $path = '/api/v1/files/nodes/'.$source;
            $cycle = $this->transition($ancestor, $target);
            self::assertSame(409, $this->surface('/api/v1/files/nodes/'.$ancestor.'/move-preview', 'POST', $cycle)->getStatusCode());
            $input = $this->transition($source, $target);
            $preview = $this->json($this->surface($path.'/move-preview', 'POST', $input));
            foreach (['sourceEtag', 'targetEtag'] as $field) {
                $body = [$field => '"stale"', 'confirmation' => $preview['confirmation']] + $input;
                self::assertSame(412, $this->surface($path.'/move-confirmed', 'POST', $body, UuidV7::generate())->getStatusCode());
            }
            [, $otherRoot] = $this->drive('private-foreign', 'company', 'org_company', $this->parent, $this->parent);
            $refused = $this->surface($path.'/move-preview', 'POST', ['targetId' => $otherRoot] + $input);
            self::assertSame(404, $refused->getStatusCode());
            self::assertStringNotContainsString('private-foreign', $refused->getContent());
            $this->folder($drive, $target, 'private-marker');
            $conflict = $this->json($this->surface($path.'/move-preview', 'POST', $this->transition($source, $target)));
            self::assertSame(['name'], $conflict['conflicts']);
            self::assertNull($conflict['confirmation']);
            self::assertSame($root, $this->admin->table('files.v_nodes')->where('id', $source)->value('parent_id'));
        }, uploadAuthorities: true);
    }

    private function assertLocalAbilityDenial(string $path, string $method): void
    {
        // These requests stop before Wire. Do not queue a CRM socket accept via surface().
        $request = Request::create($path, $method, server: [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->fixture['assertion'],
            'HTTP_FLEXCRM_COMPANY_ID' => $this->company, 'HTTP_FLEXCRM_ACTIVE_ROLE' => $this->role,
        ], content: $method === 'POST' ? '{}' : '');
        $response = $this->app->make(Kernel::class)->handle($request);
        self::assertContains($response->getStatusCode(), [403, 404, 405]);
        self::assertFalse($request->attributes->has(ScopeContext::class));
        self::assertFalse($request->attributes->has(FilesDrivePrincipal::class));
        self::assertSame(ContextKind::Missing, $this->app->make(TenantRuntime::class)->current()->kind);
        self::assertSame(0, $this->app['db']->connection('pgsql')->transactionLevel());
        $this->assertNoVaulterFrame();
    }

    private function transition(string $source, string $target): array
    {
        $etag = fn (string $node) => $this->json($this->surface('/api/v1/files/nodes/'.$node.'/inspector'))['node']['etag'];

        return ['targetId' => $target, 'sourceEtag' => $etag($source), 'targetEtag' => $etag($target)];
    }

    private function nodeJson(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        foreach (['private', 'no-cache', 'no-transform'] as $directive) {
            self::assertTrue($response->headers->hasCacheControlDirective($directive));
        }
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($body['data']['etag'], $response->headers->get('X-Vaulter-ETag'));

        return $body;
    }

    private function json(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function hierarchy(): array
    {
        [$drive, $root] = $this->drive('Shared', 'company', 'org_company', $this->company);
        $this->admin->table('files.v_node_grants')->where('node_id', $root)->update(['role_key' => 'writer']);
        $catalog = json_decode(file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/access-catalog.json'), true, flags: JSON_THROW_ON_ERROR);
        $grants = $catalog['presets']['system.account_owner']['grants'];
        $read = json_encode($grants['files.objects.read']['field_policy'], JSON_THROW_ON_ERROR);
        $write = json_encode($grants['files.objects.write']['field_policy'], JSON_THROW_ON_ERROR);
        self::assertSame(1, $this->admin->table('access.role_permissions')->where('role_id', $this->role)
            ->where('permission_key', 'files.objects.read')->update(['field_policy_json' => $read, 'fls_overrides' => $read]));
        $this->admin->table('access.role_permissions')->insert([
            'account_id' => $this->fixture['binding']['account_id'], 'role_id' => $this->role,
            'company_id' => $this->company, 'module_key' => 'files', 'entity_key' => 'objects', 'action' => 'write',
            'permission_key' => 'files.objects.write', 'effect' => 'allow', 'data_scope' => 'company',
            'field_policy_json' => $write, 'fls_overrides' => $write,
        ]);
        if ($this->admin->table('access.active_role_sessions')->where('company_id', $this->company)
            ->where('principal_id', $this->actor)->whereNull('invalidated_at')->exists()) {
            $this->switchRole($this->role);
        }
        $source = $this->folder($drive, $root, 'private-marker');
        $ancestor = $this->folder($drive, $root, 'ancestor');
        $target = $this->folder($drive, $ancestor, 'destination');

        return [$drive, $root, $source, $ancestor, $target];
    }

    private function folder(string $drive, string $parent, string $name): string
    {
        $id = UuidV7::generate();
        $this->admin->table('files.v_nodes')->insert([
            'id' => $id, 'tenant_id' => $this->company, 'drive_id' => $drive, 'parent_id' => $parent,
            'profile' => 'company', 'kind' => 'folder', 'name' => $name, 'name_key' => $name,
        ]);

        return $id;
    }
}
