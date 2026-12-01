<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Tests;

use FlexCrm\Modules\KnowledgeRag\Application\{BatchAcl, Candidates, DiscloseEvidenceTool, SearchChunks, Snippets};
use FlexCrm\Modules\KnowledgeRag\Infrastructure\EvidenceTokens;
use FlexCrm\Modules\McpHub\Contracts\{McpCallContext, McpDeadline, McpIdentity, McpPrincipal};
use Illuminate\Encryption\Encrypter;
use PHPUnit\Framework\TestCase;
use stdClass;

final class RealtimeAclRevocationTest extends TestCase
{
    public function testLiveAclPrecedesSnippetReadsAndIsRecheckedBeforeCitations(): void
    {
        $context = $this->context();
        $row = (object) ['chunk_id' => 'chunk', 'source_id' => 'source', 'binding_id' => 'binding', 'acl_epoch' => 3,
            'taint_level' => 'U_INTERNAL_CONTENT', 'taint_flags' => '[]'];
        $candidates = new class ($row) implements Candidates {
            public array $invalidation = [];
            public bool $visible = true;

            public function __construct(private stdClass $row) {}
            public function search(McpCallContext $context, string $query, int $limit, ?string $folder = null): array
            {
                TestCase::assertSame(80, $limit);

                return $this->visible ? [$this->row] : [];
            }
            public function current(McpCallContext $context, array $ids): array
            {
                return $this->visible && in_array('chunk', $ids, true) ? [$this->row] : [];
            }
            public function invalidate(McpCallContext $context, string $sourceId, int $epoch): void
            {
                $this->invalidation[] = [$sourceId, $epoch];
            }
        };
        $acl = new class implements BatchAcl {
            public bool $allowed = false;
            public int $checks = 0;
            public function decide(McpCallContext $context, array $candidates): array
            {
                $this->checks++;

                return $candidates === [] ? [] : ['chunk' => $this->allowed];
            }
        };
        $snippets = $this->createMock(Snippets::class);
        $snippets->expects($this->exactly(2))->method('read')->willReturnCallback(static function () use ($acl): string {
            self::assertTrue($acl->allowed);

            return 'confidential';
        });
        $tokens = new EvidenceTokens(new Encrypter(str_repeat('a', 32), 'AES-256-CBC'));
        $search = new SearchChunks($candidates, $acl, $snippets, $tokens);
        $disclose = new DiscloseEvidenceTool($candidates, $acl, $snippets, $tokens);

        self::assertSame([], $search->execute($context, 'confidential', 20));
        $acl->allowed = true;
        $hits = $search->execute($context, 'confidential', 20);
        self::assertCount(1, $hits);
        self::assertSame('confidential', $hits[0]['snippet']);
        $evidenceId = $hits[0]['evidence_id'];
        self::assertSame([['marker' => '@@ATOM_1@@', 'snippet' => 'confidential']], $disclose->execute($context, [$evidenceId]));
        self::assertSame([], $disclose->execute($this->context('another-actor'), [$evidenceId]));

        $acl->allowed = false;
        self::assertSame([], $search->execute($context, 'confidential', 20));
        self::assertSame([], $disclose->execute($context, [$evidenceId]));
        self::assertSame([['source', 3]], $candidates->invalidation);
        $candidates->visible = false;
        self::assertSame([], $disclose->execute($context, [$evidenceId]));
        self::assertSame([['source', 3], ['source', 3]], $candidates->invalidation);
    }

    private function context(string $actor = 'actor'): McpCallContext
    {
        $identity = new McpIdentity('account', 'incarnation', 'company', 'scoped', $actor, 'role', 'company_user', 1, 1, 1, 1);

        return new McpCallContext(new McpPrincipal($identity, 'user', null, [], [], [], []), new McpDeadline(5000, hrtime(true)), null);
    }
}
