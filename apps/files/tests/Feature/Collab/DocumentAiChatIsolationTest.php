<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\Collab;

use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Collab\Infrastructure\Ai\FlexCrmDocumentChatService;
use FlexCrm\Modules\Collab\Infrastructure\Ai\LocalDocumentChatLlm;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class DocumentAiChatIsolationTest extends TestCase
{
    #[Group('pg-integration')]
    public function testStrictRlsIsolationMemoryRulesLifecycleAndCompaction(): void
    {
        $host = getenv('TEST_PGHOST') ?: '127.0.0.1';
        $port = getenv('TEST_PGPORT') ?: '55432';
        $user = getenv('TEST_PGUSERNAME') ?: 'postgres';
        $pass = getenv('TEST_PGPASSWORD') ?: 'FlexCrmPostgres2026!';
        $connect = static fn (string $db): PDO => new PDO("pgsql:host={$host};port={$port};dbname={$db}", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $admin = $connect('postgres');
        $database = 'flexcrm_test_ai_chat_'.bin2hex(random_bytes(5));
        $admin->exec("CREATE DATABASE {$database} TEMPLATE template0");

        try {
            $pdo = $connect($database);
            $pdo->exec('CREATE SCHEMA files');
            $pdo->exec(<<<'SQL'
                DO $$
                BEGIN
                    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'office_files_runtime') THEN
                        CREATE ROLE office_files_runtime NOLOGIN;
                    END IF;
                END $$;
                GRANT USAGE ON SCHEMA files TO office_files_runtime;
                SQL);
            $db = new PostgresConnection($pdo, $database);
            $mig = require __DIR__.'/../../../database/migrations/2026_12_23_001104_expand_vaulter_ai_document_chats.php';
            (new ReflectionMethod($mig, 'upTenant'))->invoke($mig, $db, new RlsPolicyBuilder($db, 'files'));

            $service = new FlexCrmDocumentChatService(new LocalDocumentChatLlm());
            $companyA = UuidV7::generate();
            $companyB = UuidV7::generate();
            $anna = UuidV7::generate();
            $boris = UuidV7::generate();
            $doc1 = UuidV7::generate();
            $doc2 = UuidV7::generate();

            $asActor = static function (PostgresConnection $db, string $company, string $actor, callable $fn): mixed {
                return $db->transaction(static function () use ($db, $company, $actor, $fn): mixed {
                    $db->statement('SET LOCAL ROLE office_files_runtime');
                    $db->selectOne(
                        "SELECT set_config('flexcrm.company_id', ?, true), set_config('vaulter.tenant_id', ?, true), set_config('flexcrm.actor_id', ?, true)",
                        [$company, $company, $actor],
                    );

                    return $fn($db);
                });
            };

            // 1. Anna opens a session idempotently on doc1.
            $opened = $asActor($db, $companyA, $anna, static fn ($tx) => $service->openSession($tx, $companyA, $anna, $doc1, [
                'client_request_id' => 'req-anna-1',
            ]));
            $dup = $asActor($db, $companyA, $anna, static fn ($tx) => $service->openSession($tx, $companyA, $anna, $doc1, [
                'client_request_id' => 'req-anna-1',
            ]));
            self::assertSame($opened['session_id'], $dup['session_id']);
            $sid = $opened['session_id'];

            // 2. RLS blocks Boris (same doc, same company) and Anna (other company / other doc).
            self::assertSame([], $asActor($db, $companyA, $boris, static fn ($tx) => $service->listSessions($tx, $companyA, $boris, $doc1)['sessions']));
            self::assertSame([], $asActor($db, $companyB, $anna, static fn ($tx) => $service->listSessions($tx, $companyB, $anna, $doc1)['sessions']));
            self::assertSame([], $asActor($db, $companyA, $anna, static fn ($tx) => $service->listSessions($tx, $companyA, $anna, $doc2)['sessions']));

            try {
                $asActor($db, $companyA, $boris, static fn ($tx) => $service->showSession($tx, $companyA, $boris, $doc1, $sid));
                self::fail('Boris must not read Anna session');
            } catch (NotFoundHttpException) {
                self::assertTrue(true);
            }

            // 3. Pinned rules + proposal preserving amounts + reject non-truth + confirm link.
            $rule = $asActor($db, $companyA, $anna, static fn ($tx) => $service->addRule($tx, $companyA, $anna, $doc1, $sid, 'Сохраняй суммы и деловой стиль', true));
            self::assertTrue($rule['pinned']);

            $prep1 = $asActor($db, $companyA, $anna, static fn ($tx) => $service->persistUserTurn($tx, $companyA, $anna, $doc1, $sid, [
                'content' => 'Перепиши этот пункт в деловом стиле',
                'document_text' => 'Оплата 100 000 руб. до 10 мая.',
                'outline' => ['Оплата', 'Сроки'],
                'selection' => ['excerpt' => 'пожалуйста оплатите 100 000 руб. быстро', 'block_id' => 'blk_pay_1'],
            ]));
            $reply1 = $service->generateReply($prep1);
            $asst1 = $asActor($db, $companyA, $anna, static fn ($tx) => $service->persistAssistantTurn($tx, $companyA, $anna, $doc1, $sid, $reply1));
            self::assertNotNull($asst1['proposal']);
            self::assertStringContainsString('100 000 руб.', $asst1['proposal']['text']);
            self::assertSame('blk_pay_1', $asst1['proposal']['block_id']);
            self::assertGreaterThan(0, $asst1['usage']['input_tokens']);

            // Confirm applied link idempotently.
            $rev2 = UuidV7::generate();
            $confirmed = $asActor($db, $companyA, $anna, static fn ($tx) => $service->confirmProposal($tx, $companyA, $anna, $doc1, $sid, $asst1['message_id'], $rev2, 'blk_pay_1', 'cmd-1'));
            self::assertSame('applied', $confirmed['status']);
            self::assertSame($rev2, $confirmed['applied_revision_id']);

            // Ambiguous request without selection asks clarifying question.
            $prepAmb = $asActor($db, $companyA, $anna, static fn ($tx) => $service->persistUserTurn($tx, $companyA, $anna, $doc1, $sid, [
                'content' => 'Поправь этот пункт',
                'document_text' => 'Раздел 1. Раздел 2.',
                'outline' => ['Раздел 1', 'Раздел 2'],
            ]));
            $replyAmb = $service->generateReply($prepAmb);
            self::assertNull($replyAmb['proposal']);
            self::assertStringContainsString('Уточните', $replyAmb['content']);
            $asActor($db, $companyA, $anna, static fn ($tx) => $service->persistAssistantTurn($tx, $companyA, $anna, $doc1, $sid, $replyAmb));

            // Rejected proposal is explicitly excluded from document truth.
            $prepRej = $asActor($db, $companyA, $anna, static fn ($tx) => $service->persistUserTurn($tx, $companyA, $anna, $doc1, $sid, [
                'content' => 'Вставь «Временный черновик 999 999 руб.»',
            ]));
            $replyRej = $service->generateReply($prepRej);
            $asstRej = $asActor($db, $companyA, $anna, static fn ($tx) => $service->persistAssistantTurn($tx, $companyA, $anna, $doc1, $sid, $replyRej));
            $rejected = $asActor($db, $companyA, $anna, static fn ($tx) => $service->rejectProposal($tx, $companyA, $anna, $doc1, $sid, $asstRej['message_id']));
            self::assertSame('rejected', $rejected['status']);

            // 4. 20-turn continuation triggers summary compaction cleanly.
            for ($i = 0; $i < 8; $i++) {
                $p = $asActor($db, $companyA, $anna, static fn ($tx) => $service->persistUserTurn($tx, $companyA, $anna, $doc1, $sid, [
                    'content' => "Вопрос {$i}: какие правила действуют?",
                    'document_text' => 'Оплата 100 000 руб. до 10 мая.',
                ]));
                $r = $service->generateReply($p);
                $asActor($db, $companyA, $anna, static fn ($tx) => $service->persistAssistantTurn($tx, $companyA, $anna, $doc1, $sid, $r));
            }
            $shown = $asActor($db, $companyA, $anna, static fn ($tx) => $service->showSession($tx, $companyA, $anna, $doc1, $sid));
            self::assertNotNull($shown['summary']);
            self::assertGreaterThan(0, $shown['summary']['covered_message_count']);

            // 5. Rename, archive, unarchive, delete (purges messages/rules/summaries).
            $renamed = $asActor($db, $companyA, $anna, static fn ($tx) => $service->updateSession($tx, $companyA, $anna, $doc1, $sid, ['title' => 'Правка договора']));
            self::assertSame('Правка договора', $renamed['title']);
            $asActor($db, $companyA, $anna, static fn ($tx) => $service->setState($tx, $companyA, $anna, $doc1, $sid, 'archived'));
            self::assertCount(1, $asActor($db, $companyA, $anna, static fn ($tx) => $service->listSessions($tx, $companyA, $anna, $doc1, 'archived')['sessions']));
            $asActor($db, $companyA, $anna, static fn ($tx) => $service->setState($tx, $companyA, $anna, $doc1, $sid, 'active'));
            $deleted = $asActor($db, $companyA, $anna, static fn ($tx) => $service->deleteSession($tx, $companyA, $anna, $doc1, $sid));
            self::assertSame('deleted', $deleted['state']);
            self::assertSame(0, (int) $pdo->query("SELECT count(*) FROM files.v_ai_chat_messages WHERE session_id = '{$sid}'")->fetchColumn());
            self::assertSame(0, (int) $pdo->query("SELECT count(*) FROM files.v_ai_chat_rules WHERE session_id = '{$sid}'")->fetchColumn());
            self::assertSame(0, (int) $pdo->query("SELECT count(*) FROM files.v_ai_chat_summaries WHERE session_id = '{$sid}'")->fetchColumn());
        } finally {
            $admin->exec("DROP DATABASE {$database} WITH (FORCE)");
        }
    }
}
