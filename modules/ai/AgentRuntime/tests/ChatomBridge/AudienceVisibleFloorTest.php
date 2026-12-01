<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Tests\ChatomBridge;

use Chatom\Actors\Data\ActorRef;
use Chatom\Agents\Data\{AgentInvocation, AgentMessageSnapshot};
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\{MessageId, MessageView};
use Chatom\Messages\Enums\{MessageStatus, MessageType};
use Chatom\Spaces\Data\SpaceId;
use DateTimeImmutable;
use FlexCrm\Modules\AgentRuntime\Infrastructure\ChatomBridge\{AudienceAuthority, AudienceScopedRetrieval, AudienceVisibleFloor, FloorCheckedConversationAudience};
use KnowKit\Answer\Domain\{BoundedTurns, DependencyManifest, HistoryDependency, ModelBindingRef};
use KnowKit\Application\Retrieval;
use KnowKit\Chatom\{ChatomInvocationAuthorization, ConversationRouteGuard, RouteRegistrationAssertion};
use KnowKit\Chatom\Domain\{AuthorizedHistory, ConversationBinding, ConversationDenied, ConversationRef, RouteRegistration};
use KnowKit\Chatom\Port\{ConversationAudience, ConversationBindingResolver};
use KnowKit\Domain\Contract\{ContractValidator, JsonObject, SchemaSet};
use KnowKit\Domain\{ActorId, CitationRef, ConversationRoute, Decimal, InstanceId, KbId, Limit, Query, Result, RetrievalOutcome, Scope, Sha256, SourceVersionId, TenantId};
use PHPUnit\Framework\TestCase;

final class AudienceVisibleFloorTest extends TestCase
{
    private const TENANT = '01JC0000000000000000000001';
    private const SHARED = '01JC0000000000000000000002';
    private const DEAL = '01JC0000000000000000000003';

    public function testJuniorRepExcludesConfidentialDealBeforeTheRetrieverRuns(): void
    {
        $scope = $this->scope();
        $shared = new SourceVersionId(self::SHARED);
        $deal = new SourceVersionId(self::DEAL);
        $authority = $this->createMock(AudienceAuthority::class);
        $authority->expects($this->once())->method('currentGrants')->with($scope)->willReturn([
            'initiator' => [$shared, $deal],
            'bot' => [$shared, $deal],
            'participants' => ['director' => [$shared, $deal], 'junior' => [$shared]],
        ]);
        $retriever = $this->createMock(Retrieval::class);
        $retriever->expects($this->once())->method('retrieve')->with($scope,
            $this->callback(static fn (Query $query) => $query->sourceVersionIds === [$shared]), new Limit(4))
            ->willReturn(new RetrievalOutcome(Result::empty()));

        (new AudienceScopedRetrieval($retriever, new AudienceVisibleFloor($authority)))
            ->retrieve($scope, new Query('What deals are open?', [$deal, $shared]), new Limit(4));
    }

    public function testRevocationDuringGenerationAbortsBeforeSendingReplyBytes(): void
    {
        $scope = $this->scope();
        $shared = new SourceVersionId(self::SHARED);
        $citation = $this->citation();
        $revoked = false;
        $authority = $this->createMock(AudienceAuthority::class);
        $authority->method('currentGrants')->willReturnCallback(static function () use ($shared, &$revoked): array {
            return ['initiator' => [$shared], 'bot' => [$shared], 'participants' => ['junior' => $revoked ? [] : [$shared]]];
        });
        $authority->method('allowsCitation')->willReturn(true);
        $floor = new AudienceVisibleFloor($authority);

        $ref = new ConversationRef($scope->tenantId, 'messenger', 'sales', 'bot', 'binding');
        $binding = new ConversationBinding($ref, ConversationRoute::DirectChatom, $scope->kbId,
            new ModelBindingRef('model:chat'), $scope, 'viewer', 'revision', InstanceId::fromString('flexcrm'));
        $resolver = $this->createMock(ConversationBindingResolver::class);
        $resolver->method('resolve')->willReturn($binding);
        $routes = new ConversationRouteGuard(
            new RouteRegistrationAssertion([new RouteRegistration($ref, ConversationRoute::DirectChatom, 'flexcrm')]), $resolver,
        );
        $viewer = ActorRef::of('user', 'director');
        $document = MessageDocument::fromPlainText('What deals are open?');
        $id = MessageId::from('message');
        $channel = ChannelId::from('sales');
        $now = new DateTimeImmutable('2026-12-01T00:00:00Z');
        $trigger = new MessageView($id, $channel, $viewer, MessageType::Regular, MessageStatus::Sent, $document,
            'What deals are open?', false, null, null, [], null, 1, 1, null, [], [], [], null, $now, $now);
        $invocation = new AgentInvocation(null, SpaceId::from('messenger'), $channel,
            new AgentMessageSnapshot($id, $viewer, $document, 1, 1), ActorRef::of('bot', 'assistant'),
            'flexcrm.reply', 1, 'invocation', 'team_private');
        $history = new AuthorizedHistory($binding, $viewer, $trigger, [$trigger], new BoundedTurns());
        $audience = new FloorCheckedConversationAudience($this->createStub(ConversationAudience::class), $floor);
        $authorization = new ChatomInvocationAuthorization($routes, $audience, $binding, $invocation, $history);
        $dependencies = new DependencyManifest(new Sha256(hash('sha256', $trigger->body)), [$citation], [
            new HistoryDependency($scope->tenantId, $history->manifestRef(), 'empty', new Sha256(hash('sha256', ''))),
        ]);

        $authorization->assertCurrent();
        $authorization->assertCurrent($dependencies);
        $revoked = true;
        $published = '';
        try {
            $authorization->assertCurrent($dependencies);
            $published = 'Generated reply';
            self::fail('The slot was allowed to commit after a channel ACL revocation.');
        } catch (ConversationDenied) {
            self::assertSame('', $published);
        }
    }

    private function scope(): Scope
    {
        return new Scope(new TenantId(self::TENANT), new KbId(self::TENANT), new ActorId(self::TENANT),
            'messenger.agent_reply', new Decimal('1'), new Sha256(str_repeat('a', 64)));
    }

    private function citation(): CitationRef
    {
        // The citation schema fixture isolates authorization from unrelated span-validation rules.
        $id = 'urn:knowkit:schema:citation-ref:1.0';
        $schemas = new SchemaSet([$id => new JsonObject([
            '$id' => $id, '$schema' => SchemaSet::DIALECT, 'type' => 'object', 'x-knowkit-maxDocumentBytes' => 4096,
        ])]);

        return new CitationRef(new JsonObject([
            'tenantId' => self::TENANT, 'sourceVersionId' => self::SHARED,
        ]), new ContractValidator($schemas));
    }
}
