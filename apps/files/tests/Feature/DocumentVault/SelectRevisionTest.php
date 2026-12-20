<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentVault;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\DocumentVault\Application\Actions\SelectRevisionAction;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

require_once __DIR__.'/ProjectWireAdmissionTest.php';

abstract class RevisionCase extends ProjectFilesCase
{
    protected function authorizeSelection(bool $write = false): void
    {
        $catalog = json_decode(file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/access-catalog.json'), true, flags: JSON_THROW_ON_ERROR);
        $grants = $catalog['presets']['system.account_owner']['grants'];
        $read = json_encode($grants['files.objects.read']['field_policy'], JSON_THROW_ON_ERROR);
        self::assertSame(1, $this->admin->table('access.role_permissions')->where('role_id', $this->role)
            ->where('permission_key', 'files.objects.read')->update(['field_policy_json' => $read, 'fls_overrides' => $read]));
        if ($write) {
            $policy = $grants['files.objects.write']['field_policy'];
            self::assertSame('read_write', $policy['fields']['revisions.keep_forever']['mode']);
            $encoded = json_encode($policy, JSON_THROW_ON_ERROR);
            $this->admin->table('access.role_permissions')->insert([
                'account_id' => $this->fixture['binding']['account_id'], 'role_id' => $this->role,
                'company_id' => $this->company, 'module_key' => 'files', 'entity_key' => 'objects', 'action' => 'write',
                'permission_key' => 'files.objects.write', 'effect' => 'allow', 'data_scope' => 'company',
                'field_policy_json' => $encoded, 'fls_overrides' => $encoded,
            ]);
        }
    }

    /** A published node with two versions in the guarded company clone. */
    protected function revisions(string $kind = 'file', bool $writer = false): array
    {
        $existing = $this->admin->table('files.v_drives')
            ->where('tenant_id', $this->company)
            ->where('owner_type', 'org_company')
            ->where('owner_id', $this->company)
            ->where('profile', 'company')
            ->first(['id', 'root_node_id']);
        [$drive, $root] = $existing !== null
            ? [$existing->id, $existing->root_node_id]
            : $this->drive('Shared', 'company', 'org_company', $this->company);
        $roleKey = $writer ? 'writer' : 'reader';
        $updated = $this->admin->transaction(function () use ($root, $roleKey): int {
            $this->admin->selectOne("SELECT set_config('flexcrm.company_id', ?, true), set_config('vaulter.tenant_id', ?, true)", [$this->company, $this->company]);

            return $this->admin->table('files.v_node_grants')->where('node_id', $root)->where('subject_id', $this->actor)->update(['role_key' => $roleKey]);
        });
        if ($updated === 0) {
            $this->admin->transaction(function () use ($root, $roleKey): void {
                $this->admin->selectOne("SELECT set_config('flexcrm.company_id', ?, true), set_config('vaulter.tenant_id', ?, true)", [$this->company, $this->company]);
                $this->admin->table('files.v_node_grants')->insert([
                    'tenant_id' => $this->company, 'id' => UuidV7::generate(), 'node_id' => $root,
                    'subject_type' => 'org_user', 'subject_id' => $this->actor,
                    'role_key' => $roleKey, 'role_version' => 1, 'scope' => 'subtree',
                ]);
            });
        }
        $tenant = ['tenant_id' => $this->company];
        $node = UuidV7::generate();
        $owner = UuidV7::generate();
        $first = UuidV7::generate();
        $head = UuidV7::generate();
        $this->admin->table('files.v_nodes')->insert($tenant + [
            'id' => $node, 'drive_id' => $drive, 'parent_id' => $root, 'kind' => $kind, 'profile' => 'company',
            'name' => 'private-marker-'.$node, 'name_key' => 'private-marker-'.$node, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $document = ['type' => 'vaulter/rich-text', 'schema_version' => 1, 'state_version' => 2];
        $this->admin->table('files.v_'.$kind.'s')->insert($tenant + [
            'id' => $owner, 'node_id' => $node, 'revision_count' => 2, 'created_at' => now(), 'updated_at' => now(),
        ] + ($kind === 'document' ? $document : []));
        foreach ([1 => $first, 2 => $head] as $number => $id) {
            $row = $tenant + ['id' => $id, $kind.'_id' => $owner, 'number' => $number, 'created_at' => now()];
            if ($kind === 'document') {
                $this->admin->table('files.v_document_revisions')->insert($row + ['state_version' => $number] + $document);
                $content = '{"type":"doc","content":[{"type":"paragraph"}]}';
                $this->admin->table('files.v_document_revision_payloads')->insert($tenant + [
                    'revision_id' => $id, 'content' => $content, 'content_hash' => hash('sha256', $content), 'content_size' => strlen($content),
                ]);
                continue;
            }

            $blob = UuidV7::generate();
            $bytes = ['sha256' => hash('sha256', $id), 'size_bytes' => strlen($id), 'committed_at' => now()];
            $this->admin->table('files.v_blobs')->insert($tenant + $bytes + [
                'id' => $blob, 'scope_key' => 'tenant:'.$this->company, 'storage_key' => $blob, 'status' => 'committed', 'ref_count' => 1,
            ]);
            $this->admin->table('files.v_file_revisions')->insert($row + $bytes + [
                'blob_id' => $blob, 'original_name' => 'private-marker', 'scan_status' => 'clean',
                'status' => $number === 1 ? 'superseded' : 'committed',
            ]);
        }
        $this->admin->table('files.v_'.$kind.'s')->where('id', $owner)->update(['current_revision_id' => $head]);

        return [$node, $first, $head, $root];
    }
}

final class SelectRevisionTest extends RevisionCase
{
    public function testSelectionRequiresAnExactPinAndProtectsTheRouteAndLivePrecondition(): void
    {
        $node = UuidV7::generate();
        $old = UuidV7::generate();
        $head = UuidV7::generate();
        $type = SelectRevisionAction::INPUT;
        $pin = new $type($node, 'pin', 'task_result', $old);
        self::assertSame($old, $pin->select($head));
        self::assertSame($head, (new $type($node, 'live', 'message_attachment'))->select($head));
        $route = static function (string $body) use ($node): Request {
            $path = '/api/v1/files/nodes/'.$node.'/resolve-pointer';
            $request = Request::create($path, 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
            $route = (new Route('POST', '/api/v1/files/nodes/{node}/resolve-pointer', static fn () => null))->bind($request);
            $request->setRouteResolver(static fn () => $route);

            return $request;
        };
        $body = json_encode(['purpose' => 'task_result', 'revisionId' => $old, 'mode' => 'pin'], JSON_THROW_ON_ERROR);
        $pin->validateRequest($route($body));
        foreach ([
            static fn () => new $type($node, 'pin', 'task_result'),
            static fn () => new $type($node, 'live', 'task_result'),
            static fn () => new $type($node, 'live', 'other'),
            static fn () => new $type($node, 'pin', 'message_attachment', 'bad'),
            static fn () => $pin->validateRequest($route('{"node":"'.$node.'",'.substr($body, 1))),
            static fn () => $pin->validateRequest($route('{"companyId":"'.$old.'",'.substr($body, 1))),
        ] as $invalid) {
            try {
                $invalid();
                self::fail('An invalid revision selection was accepted.');
            } catch (UnprocessableEntityHttpException $error) {
                self::assertSame(422, $error->getStatusCode());
            }
        }
        try {
            $pin->validateRequest($route('{"m\u006fde":"live",'.substr($body, 1)));
            self::fail('Duplicate JSON keys were accepted.');
        } catch (DomainProblem $error) {
            self::assertSame(400, $error->httpStatus());
        }
        $this->expectException(ConflictHttpException::class);
        (new $type($node, 'live', 'message_attachment', $old))->select($head);
    }

    public function testPublishedHeadAndHistoricalPinStaySeparateAndSelectionNeverRetains(): void
    {
        $this->withWorkspace(function (): void {
            $this->authorizeSelection();
            [$node, $old, $head, $root] = $this->revisions();
            $path = '/api/v1/files/nodes/'.$node.'/resolve-pointer';
            $live = ['mode' => 'live', 'purpose' => 'message_attachment'];
            $pin = ['mode' => 'pin', 'purpose' => 'task_result', 'revisionId' => $old];
            foreach ([[$live, $head], [$pin, $old]] as [$input, $id]) {
                $response = $this->surface($path, 'POST', $input);
                self::assertSame(200, $response->getStatusCode(), $response->getContent());
                self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
                $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame($input['mode'], $body['mode']);
                self::assertSame('clean', $body['scan']);
                self::assertSame($id, $body['revisionId']);
                self::assertSame('file', $body['revisionKind']);
                self::assertTrue(UuidV7::isValid($body['pointerRef']));
                self::assertGreaterThan(time(), strtotime($body['expiresAt']));
                self::assertStringNotContainsString('private-marker', $response->getContent());
            }
            self::assertSame(409, $this->surface($path, 'POST', $live + ['revisionId' => $old])->getStatusCode());
            [, $other] = $this->revisions();
            self::assertSame(404, $this->surface($path, 'POST', ['revisionId' => $other] + $pin)->getStatusCode());
            $revision = $this->admin->table('files.v_file_revisions')->where('id', $old);
            self::assertFalse($revision->value('keep_forever'));
            foreach (['pending', 'failed', 'infected', 'not_required'] as $scan) {
                $revision->update(['scan_status' => $scan]);
                $denied = $this->surface($path, 'POST', $pin);
                self::assertSame(422, $denied->getStatusCode());
                self::assertStringNotContainsString('pointerRef', $denied->getContent());
            }
            $revision->update(['scan_status' => 'clean']);
            $blobId = $this->admin->table('files.v_file_revisions')->where('id', $old)->value('blob_id');
            $this->admin->table('files.v_blobs')->where('id', $blobId)->update(['integrity_failed_at' => now()]);
            self::assertSame(422, $this->surface($path, 'POST', $pin)->getStatusCode());
            $this->admin->table('files.v_node_grants')->where('node_id', $root)->update(['expires_at' => now()->subMinute()]);
            self::assertSame(404, $this->surface($path, 'POST', $live)->getStatusCode());
        });
    }
}
