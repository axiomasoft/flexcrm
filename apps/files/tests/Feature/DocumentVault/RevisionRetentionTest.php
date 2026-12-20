<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentVault;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\DocumentVault\Application\Actions\RetainRevisionAction;
use FlexCrm\Modules\DocumentVault\Presentation\Wire\ResolvePointerWireHandler;
use FlexCrm\Modules\DocumentVault\Presentation\Wire\RetainRevisionWireHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

require_once __DIR__.'/ResolvePointerWireTest.php';

final class RevisionRetentionTest extends RevisionWireCase
{
    public function testSignedRetentionBindsItsOperationAndRechecksTheExactStoredReceipt(): void
    {
        $this->operation = UuidV7::generate();
        $this->key = UuidV7::generate();
        $operation = RetainRevisionWireHandler::operation();
        $body = [
            'nodeId' => UuidV7::generate(), 'revisionId' => UuidV7::generate(),
            'purpose' => 'task_result', 'operationId' => $this->operation,
        ];
        [, $receiver, $wire] = $this->signRevision($operation, $body);
        $call = $receiver->verifyRequest($wire, $operation);
        $input = ResolvePointerWireHandler::validate($call);
        self::assertSame($this->key, $call->idempotencyKey);
        self::assertSame('pin', $input->mode);
        $headers = $wire->headers;
        unset($headers[$receiver->headers->idempotencyKey()]);
        foreach ([
            [new WireRequest('POST', $wire->path, $headers, $wire->body), 'invalid_idempotency_key'],
            [new WireRequest('POST', $wire->path, $wire->headers, str_replace($input->node, UuidV7::generate(), $wire->body)), 'content_digest_mismatch'],
        ] as [$invalid, $code]) {
            try {
                $receiver->verifyRequest($invalid, $operation);
                self::fail('An unbound or altered mutation was admitted.');
            } catch (WireError $error) {
                self::assertSame($code, $error->errorCode);
            }
        }
        $receipt = [
            'nodeId' => $input->node, 'revisionId' => $input->revisionId, 'operationId' => $this->operation,
            'retention' => 'keep_forever', 'receiptRef' => UuidV7::generate(),
        ];
        $replay = WireResult::applied((object) $receipt)->asReplay();
        RetainRevisionAction::confirmReplay($replay, $input, $call->operationId, true);
        self::assertSame($receipt['receiptRef'], $replay->data->receiptRef);
        foreach ([
            ['operationId' => UuidV7::generate()], ['mode' => 'live'], ['revisionId' => null],
            ['retention' => 'release'], ['companyId' => UuidV7::generate()],
        ] as $invalid) {
            [, $receiver, $wire] = $this->signRevision($operation, $invalid + $body);
            try {
                ResolvePointerWireHandler::validate($receiver->verifyRequest($wire, $operation));
                self::fail('An invalid retention command was accepted.');
            } catch (WireError $error) {
                self::assertSame(422, $error->status);
            }
        }
        foreach ([
            [[], false], [['revisionId' => UuidV7::generate()], true], [['nodeId' => UuidV7::generate()], true],
            [['operationId' => UuidV7::generate()], true], [['receiptRef' => 'invalid'], true],
            [['retention' => 'released'], true], [['private' => 'untrusted'], true],
        ] as [$changes, $retained]) {
            $stored = WireResult::applied((object) ($changes + $receipt))->asReplay();
            try {
                RetainRevisionAction::confirmReplay($stored, $input, $call->operationId, $retained);
                self::fail('An unconfirmed retention was replayed.');
            } catch (WireError $error) {
                self::assertSame(409, $error->status);
            }
        }
    }

    public function testLostSignedReceiptAndRetryRetainOneExactRevisionForEachKind(): void
    {
        $this->withWorkspace(function (): void {
            $this->authorizeSelection(write: true);
            $this->seedProject();
            $operation = RetainRevisionWireHandler::operation();
            foreach (['file', 'document'] as $kind) {
                [$node, $first, $head, $root] = $this->revisions($kind, writer: true);
                $this->key = UuidV7::generate();
                $this->operation = UuidV7::generate();
                $body = ['nodeId' => $node, 'revisionId' => $first, 'purpose' => 'task_result', 'operationId' => $this->operation];

                // Discard the first response after dispatch. Only persisted owner state can identify its receipt.
                [, , $wire] = $this->signRevision($operation, $body);
                $request = Request::create('https://files.local'.$operation->path, 'POST', content: $wire->body);
                $request->headers->add($wire->headers);
                $discarded = $this->app->make(Kernel::class)->handle($request);
                unset($discarded);
                $commands = $this->admin->table('files.files_wire_commands')->where('operation_name', $operation->name)
                    ->where('idempotency_key', $this->key);
                self::assertSame(1, $commands->count());
                $receipt = json_decode($commands->value('response_data'), false, flags: JSON_THROW_ON_ERROR);
                $replayed = $this->revisionCall($operation, $body);
                self::assertTrue($replayed->replayed);
                self::assertEquals($receipt, $replayed->data);
                self::assertSame('keep_forever', $receipt->retention);
                self::assertSame($first, $receipt->revisionId);
                self::assertSame($node, $receipt->nodeId);
                self::assertSame($this->operation, $receipt->operationId);
                $this->revisionCall($operation, ['revisionId' => $head] + $body, 409);
                self::assertSame(1, $commands->count());
                $table = 'files.v_'.$kind.'_revisions';
                self::assertTrue($this->admin->table($table)->where('id', $first)->value('keep_forever'));
                self::assertFalse($this->admin->table($table)->where('id', $head)->value('keep_forever'));
                self::assertFalse($this->admin->table('files.doc_legal_holds')->where('company_id', $this->company)->exists());

                $url = '/api/vaulter/v1/'.$kind.'s/'.$node.'/revisions/'.$first;
                $blocked = $this->surface($url, 'PATCH', ['keep_forever' => false]);
                self::assertSame(423, $blocked->getStatusCode(), $blocked->getContent());
                self::assertTrue($this->admin->table($table)->where('id', $first)->value('keep_forever'));
                $denied = $this->surface('/api/vaulter/v1/nodes/'.$node.'/trash', 'POST', key: '"'.UuidV7::generate().'"',
                    etag: $this->surface('/api/vaulter/v1/nodes/'.$node)->headers->get('X-Vaulter-ETag'));
                self::assertSame(423, $denied->getStatusCode(), $denied->getContent());
                self::assertNull($this->admin->table('files.v_nodes')->where('id', $node)->value('trashed_at'));
                $this->admin->transaction(function () use ($root): void {
                    $this->admin->selectOne("SELECT set_config('flexcrm.company_id', ?, true), set_config('vaulter.tenant_id', ?, true)", [$this->company, $this->company]);
                    $this->admin->table('files.v_node_grants')->where('node_id', $root)->update(['role_key' => 'reader']);
                });
                $this->revisionCall($operation, $body, 403);
                $this->admin->transaction(function () use ($root): void {
                    $this->admin->selectOne("SELECT set_config('flexcrm.company_id', ?, true), set_config('vaulter.tenant_id', ?, true)", [$this->company, $this->company]);
                    $this->admin->table('files.v_node_grants')->where('node_id', $root)->delete();
                });
                $this->revisionCall($operation, $body, 404);
            }
        }, uploadAuthorities: true);
    }

    public function testUnsafeRevisionDoesNotChangeRetentionOrProduceAReceipt(): void
    {
        $this->withWorkspace(function (): void {
            $this->authorizeSelection(write: true);
            $this->seedProject();
            [$node, $first] = $this->revisions(writer: true);
            $revision = $this->admin->table('files.v_file_revisions')->where('id', $first);
            $revision->update(['scan_status' => 'infected', 'quarantined_at' => now()]);
            $this->revisionCall(RetainRevisionWireHandler::operation(), [
                'nodeId' => $node, 'revisionId' => $first, 'purpose' => 'task_result', 'operationId' => $this->operation,
            ], 422);
            self::assertFalse($revision->value('keep_forever'));
            self::assertFalse($this->admin->table('files.files_wire_commands')->where('idempotency_key', $this->key)->exists());
        }, uploadAuthorities: true);
    }
}
