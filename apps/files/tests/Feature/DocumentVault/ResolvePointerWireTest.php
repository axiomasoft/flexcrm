<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentVault;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireSigner;
use FlexChassis\Wire\Signing\WireSignatureVerifier;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\DocumentVault\Presentation\Wire\ResolvePointerWireHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;

require_once __DIR__.'/SelectRevisionTest.php';

abstract class RevisionWireCase extends RevisionCase
{
    protected function seedProject(): void
    {
        parent::seedProject();
        $this->versions['org_epoch'] = max(
            (int) $this->versions['org_epoch'],
            (int) $this->admin->table('org.tree_meta')->value('hierarchy_epoch'),
        );
    }

    /** @return array{WireProtocol, WireProtocol, WireRequest} */
    protected function signRevision(WireOperation $operation, array $body, string $issuer = 'crm', string $audience = 'files'): array
    {
        $keys = isset($this->fixture) ? new MountedWireKeys(new FileSecrets($this->fixture['mount'])) : new class implements KeyRingInterface {
            private array $keys = [];

            public function signingKey(string $issuerCell): WireKey
            {
                return $this->keys[$issuerCell] ??= new WireKey('active', random_bytes(32));
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'active' ? $this->signingKey($issuerCell) : null;
            }
        };
        $protocol = static fn (string $cell) => new WireProtocol(new WireHeaderConfig(
            'FlexCrm', $cell, ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central',
            signatureSuffix: 'Context-Sig', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode',
        ), $keys, nonceStore: new InMemoryRingNonceStore());
        $sender = $protocol($issuer);
        $context = WireContext::fromClaims(($this->versions ?? []) + [
            'role_revision' => 1, 'policy_epoch' => 1, 'org_epoch' => 1, 'access_epoch' => 1,
            'account_id' => $this->fixture['binding']['account_id'] ?? UuidV7::generate(),
            'incarnation' => $this->fixture['binding']['incarnation'] ?? 'test',
            'company_id' => $this->company ?? UuidV7::generate(), 'company_mode' => 'scoped',
            'actor_id' => $this->actor ?? UuidV7::generate(), 'active_role_id' => $this->role ?? UuidV7::generate(),
            'active_role_slug' => 'company_admin', 'issuer_cell' => $issuer, 'audience_cell' => $audience,
            'issued_at_unix_ms' => (int) (microtime(true) * 1000), 'nonce' => bin2hex(random_bytes(16)), 'hop_count' => 0,
        ], $sender->headers);
        $wire = $sender->request($operation, $context, $this->operation ?? UuidV7::generate(),
            $operation->mutation ? $this->key : null, json_encode($body, JSON_THROW_ON_ERROR),
            5000, '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01');

        if (isset($this->fixture)) {
            $token = $this->fixture['assertion'];
            $challenge = (new JcsCanonicalizer())->canonicalizeValue([
                'issuer' => $issuer, 'audience' => 'crm', 'path' => $wire->path,
                'context' => $wire->header('FlexCrm-Context'), 'signature' => $wire->header('FlexCrm-Context-Sig'),
                'operation_id' => $wire->header('FlexCrm-Operation-Id'), 'credential_sha256' => hash('sha256', $token),
            ], zeroFloat: true);
            $transport = new CurlWireTransport(['crm' => $this->fixture['origin']], function (string $url) {
                $curl = curl_init($url);
                self::assertNotFalse($curl);
                self::assertTrue(curl_setopt($curl, CURLOPT_CAINFO, $this->fixture['mount'].'/ca.pem'));

                return $curl;
            });
            $this->expectAdmission();
            $reply = $transport->send(new WireRequest('POST', '/internal/v1/access/files-drive-admission', [
                'Authorization' => 'Bearer '.$token, 'Accept' => 'application/json', 'Content-Type' => 'application/json',
                'FlexCrm-Admission-Sig' => (new WireSigner($keys))->sign($issuer, "flexcrm:files-drive:wire:v1\n".$challenge),
            ], $challenge), 'crm', 3000);
            self::assertSame(200, $reply->status);
            self::assertCount(1, $reply->headers['flexcrm-admission-sig']);
            $signature = $reply->headers['flexcrm-admission-sig'][0];
            (new WireSignatureVerifier($keys))->verify('crm', $signature, "flexcrm:files-drive:wire-proof:v1\n".$reply->body);
            $wire = new WireRequest('POST', $wire->path, $wire->headers + [
                'FlexCrm-Admission' => sodium_bin2base64($reply->body, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
                'FlexCrm-Admission-Sig' => $signature,
            ], $wire->body);
        }

        return [$sender, $protocol('files'), $wire];
    }

    protected function revisionCall(WireOperation $operation, array $body, int $status = 200): WireResult
    {
        [$sender, , $wire] = $this->signRevision($operation, $body);
        $request = Request::create('https://files.local'.$operation->path, 'POST', content: $wire->body);
        $request->headers->add($wire->headers);
        $response = $this->app->make(Kernel::class)->handle($request);
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        $receipt = $sender->verifyResponse($wire, 'files', new WireResponse(
            $response->getStatusCode(), $response->headers->all(), (string) $response->getContent(),
        ));
        self::assertSame($this->operation, $receipt->operationId);
        self::assertSame($status, $receipt->result->status);
        self::assertSame(ContextKind::Missing, $this->app->make(TenantRuntime::class)->current()->kind);
        self::assertSame(0, $this->app['db']->connection('pgsql')->transactionLevel());
        if ($status !== 200) {
            self::assertNull($receipt->result->data);
        }

        return $receipt->result;
    }
}

final class ResolvePointerWireTest extends RevisionWireCase
{
    public function testSignedReadRejectsWrongAudienceIssuerPurposeDuplicateNonceAndUntrustedFields(): void
    {
        $operation = ResolvePointerWireHandler::operation();
        $body = ['nodeId' => UuidV7::generate(), 'purpose' => 'message_attachment', 'mode' => 'live'];
        [, $receiver, $wire] = $this->signRevision($operation, $body, 'messenger');
        $call = $receiver->verifyRequest($wire, $operation);
        $input = ResolvePointerWireHandler::validate($call);
        self::assertSame($body['nodeId'], $input->node);
        self::assertSame('live', $input->mode);
        self::assertFalse($call->operation->mutation);
        try {
            $receiver->verifyRequest($wire, $operation);
            self::fail('A replayed read was accepted.');
        } catch (WireError $error) {
            self::assertSame('replay_detected', $error->errorCode);
        }
        foreach ([
            ['messenger', 'feed', $body, 403],
            ['crm', 'files', $body, 403],
            ['feed', 'files', $body, 403],
            ['feed', 'files', ['purpose' => 'feed_post_subject', 'mode' => 'pin'] + $body, 403],
            ['messenger', 'files', ['purpose' => 'task_result'] + $body, 403],
            ['messenger', 'files', $body + ['actorId' => UuidV7::generate()], 422],
            ['messenger', 'files', $body + ['revisionId' => null], 422],
            ['messenger', 'files', ['mode' => 'pin'] + $body, 422],
        ] as [$issuer, $audience, $invalid, $status]) {
            [, $receiver, $wire] = $this->signRevision($operation, $invalid, $issuer, $audience);
            try {
                ResolvePointerWireHandler::validate($receiver->verifyRequest($wire, $operation));
                self::fail('An invalid signed pointer request was admitted.');
            } catch (WireError $error) {
                self::assertSame($status, $error->status);
            }
        }
        $feedBody = ['nodeId' => UuidV7::generate(), 'purpose' => 'feed_post_subject', 'mode' => 'live'];
        [, $feedReceiver, $feedWire] = $this->signRevision($operation, $feedBody, 'feed');
        $feedInput = ResolvePointerWireHandler::validate($feedReceiver->verifyRequest($feedWire, $operation));
        self::assertSame($feedBody['nodeId'], $feedInput->node);
        self::assertSame('live', $feedInput->mode);
        [$sender, $receiver, $wire] = $this->signRevision($operation, $body, 'messenger');
        $request = Request::create('https://files.local'.$operation->path, 'POST', content: $wire->body);
        $request->headers->add($wire->headers);
        $response = ResolvePointerWireHandler::dispatch($request, $receiver, $operation, static fn () => self::fail('Unbound request executed.'));
        $receipt = $sender->verifyResponse($wire, 'files', new WireResponse(
            $response->getStatusCode(), $response->headers->all(), (string) $response->getContent(),
        ));
        self::assertSame(403, $receipt->result->status);
        self::assertNull($receipt->result->data);
    }

    public function testSignedReadDoesNotRetainOrGrantAccessAfterRevocation(): void
    {
        $this->withWorkspace(function (): void {
            $this->authorizeSelection();
            $this->seedProject();
            [$node, $first, , $root] = $this->revisions();
            $body = ['nodeId' => $node, 'purpose' => 'task_result', 'mode' => 'pin', 'revisionId' => $first];
            $operation = ResolvePointerWireHandler::operation();
            $result = $this->revisionCall($operation, $body);
            self::assertSame($first, $result->data->revisionId);
            self::assertSame('clean', $result->data->scan);
            self::assertSame('file', $result->data->revisionKind);
            self::assertTrue(UuidV7::isValid($result->data->pointerRef));
            self::assertFalse($this->admin->table('files.v_file_revisions')->where('id', $first)->value('keep_forever'));
            self::assertFalse($this->admin->table('files.files_wire_commands')->where('operation_name', $operation->name)->exists());
            $this->admin->transaction(function () use ($root): void {
                $this->admin->selectOne("SELECT set_config('flexcrm.company_id', ?, true), set_config('vaulter.tenant_id', ?, true)", [$this->company, $this->company]);
                $this->admin->table('files.v_node_grants')->where('node_id', $root)->delete();
            });
            $this->revisionCall($operation, $body, 404);
        });
    }
}
