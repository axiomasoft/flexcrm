<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\Collab;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Collab\Application\Dtos\ReadRevisionStateInput;
use FlexCrm\Tests\OfficeFiles\Feature\DocumentVault\WorkspaceDriveCase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

require_once __DIR__.'/../DocumentVault/WorkspaceDriveIsolationTest.php';

final class ReadRevisionStateTest extends WorkspaceDriveCase
{
    public function testOnlyOneExplicitRevisionCanBeBoundToTheRoute(): void
    {
        $node = UuidV7::generate();
        $revision = UuidV7::generate();
        $input = new ReadRevisionStateInput($node, $revision);
        $query = 'revisionId='.$revision;
        $request = static function (string $query) use ($node): Request {
            $request = Request::create('/api/v1/docs/'.$node.'/revision-state?'.$query);
            $route = (new Route('GET', '/api/v1/docs/{id}/revision-state', static fn () => null))->bind($request);
            $request->setRouteResolver(static fn () => $route);

            return $request;
        };
        $input->validateRequest($request($query));
        (new ReadRevisionStateInput($node))->validateRequest($request(''));
        foreach ([
            static fn () => new ReadRevisionStateInput('invalid'),
            static fn () => new ReadRevisionStateInput($node, ''),
            static fn () => $input->validateRequest($request('')),
            static fn () => $input->validateRequest($request($query.'&id='.$node)),
            static fn () => $input->validateRequest($request($query.'&'.$query)),
            static fn () => $input->validateRequest($request('revisionId[]='.$revision)),
            static fn () => (new ReadRevisionStateInput($revision))->validateRequest($request('')),
        ] as $invalid) {
            try {
                $invalid();
                self::fail('An ambiguous revision request was accepted.');
            } catch (UnprocessableEntityHttpException $error) {
                self::assertSame(422, $error->getStatusCode());
            }
        }
    }

    public function testAnExplicitPinSurvivesANewHeadButNeverUnpinOrRevocation(): void
    {
        $this->withWorkspace(function (): void {
            $catalog = json_decode(file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/access-catalog.json'), true, flags: JSON_THROW_ON_ERROR);
            $read = json_encode($catalog['presets']['system.account_owner']['grants']['files.objects.read']['field_policy'], JSON_THROW_ON_ERROR);
            self::assertSame(1, $this->admin->table('access.role_permissions')->where('role_id', $this->role)
                ->where('permission_key', 'files.objects.read')->update(['field_policy_json' => $read, 'fls_overrides' => $read]));
            if ($this->admin->table('access.active_role_sessions')->where('company_id', $this->company)
                ->where('principal_id', $this->actor)->whereNull('invalidated_at')->exists()) {
                $this->switchRole($this->role);
            }
            [$drive, $root] = $this->drive('documents', 'company', 'org_company', $this->company);
            [$node, $doc, $pin] = $this->document($this->company, $drive, $root);
            [$sibling, , $other] = $this->document($this->company, $drive, $root);
            [$remote, $parent] = $this->drive('parent', 'company', 'org_company', $this->parent, $this->parent);
            [$hidden, , $secret] = $this->document($this->parent, $remote, $parent);
            $path = '/api/v1/docs/'.$node.'/revision-state';
            $snapshot = $path.'?revisionId='.$pin;
            $prior = $this->state($snapshot);
            self::assertSame('pin', $prior['mode']);
            self::assertSame(['revisionId' => $pin, 'version' => 4], $prior['pin']);
            self::assertNotContains('redact', $prior['capabilities']);

            $new = $this->checkpoint($this->company, $doc, 2, 7);
            $head = $this->state($path);
            self::assertSame('head', $head['mode']);
            self::assertSame(7, $head['version']);
            self::assertNull($head['pin']);
            self::assertSame($new, $head['head']['revisionId']);
            $after = $this->state($snapshot);
            self::assertSame($prior['pin'], $after['pin']);
            self::assertSame(4, $after['version']);
            self::assertSame($head['head'], $after['head']);
            self::assertSame($after, $this->state($snapshot));
            foreach ([
                $path.'?revisionId='.$new, $path.'?revisionId='.$other, $path.'?revisionId='.$secret,
                '/api/v1/docs/'.$sibling.'/revision-state?revisionId='.$pin,
                '/api/v1/docs/'.$hidden.'/revision-state?revisionId='.$secret,
            ] as $url) {
                $missing = $this->surface($url);
                self::assertSame(404, $missing->getStatusCode());
                foreach ([$secret, $pin, $other, $new] as $private) {
                    self::assertStringNotContainsString($private, $missing->getContent());
                }
            }

            $pins = $this->admin->table('files.v_document_revision_pins')->where('revision_id', $pin);
            $pins->update(['pinned_at' => now()->subHour(), 'expires_at' => now()->subMinute()]);
            self::assertSame(404, $this->surface($snapshot)->getStatusCode());
            $pins->delete();
            self::assertSame(404, $this->surface($snapshot)->getStatusCode());
            $this->admin->transaction(function () use ($root): void {
                $this->admin->selectOne("SELECT set_config('flexcrm.company_id', ?, true), set_config('vaulter.tenant_id', ?, true)", [$this->company, $this->company]);
                $this->admin->table('files.v_node_grants')->where('node_id', $root)->delete();
            });
            foreach ([$path, '/api/v1/docs/'.$sibling.'/revision-state?revisionId='.$other] as $url) {
                $denied = $this->surface($url);
                self::assertContains($denied->getStatusCode(), [403, 404]);
                self::assertStringNotContainsString($new, $denied->getContent());
                self::assertStringNotContainsString($other, $denied->getContent());
            }
        });
    }

    private function state(string $path): array
    {
        $response = $this->surface($path);
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $result = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('document', $result['kind']);
        self::assertContains('read', $result['capabilities']);
        self::assertArrayNotHasKey('content', $result);

        return $result;
    }

    private function document(string $company, string $drive, string $root): array
    {
        $node = UuidV7::generate();
        $doc = UuidV7::generate();
        $this->admin->table('files.v_nodes')->insert([
            'id' => $node, 'tenant_id' => $company, 'drive_id' => $drive, 'parent_id' => $root,
            'profile' => 'company', 'kind' => 'document', 'name' => $node, 'name_key' => $node,
        ]);
        $this->admin->table('files.v_documents')->insert([
            'id' => $doc, 'tenant_id' => $company, 'node_id' => $node,
            'type' => 'vaulter/rich-text', 'schema_version' => 2, 'write_mode' => 'snapshot',
        ]);
        $revision = $this->checkpoint($company, $doc, 1, 4);
        $this->admin->table('files.v_document_revision_pins')->insert([
            'tenant_id' => $company, 'document_id' => $doc, 'revision_id' => $revision,
            'pin_reason' => 'manual_version', 'source_generation' => 0, 'source_position' => 4,
            'pinned_by_subject' => 'org_user:'.$this->actor,
        ]);

        return [$node, $doc, $revision];
    }

    private function checkpoint(string $company, string $doc, int $number, int $version): string
    {
        $id = UuidV7::generate();
        $this->admin->table('files.v_document_revisions')->insert([
            'tenant_id' => $company, 'document_id' => $doc, 'id' => $id,
            'number' => $number, 'type' => 'vaulter/rich-text', 'schema_version' => 2,
            'state_version' => $version, 'status' => 'committed',
        ]);
        $this->admin->table('files.v_documents')->where('id', $doc)->update([
            'current_revision_id' => $id, 'revision_count' => $number,
            'state_version' => $version, 'checkpoint_state_version' => $version,
        ]);

        return $id;
    }
}
