<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Application\TokenManagementFacade;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Infrastructure\Search\NullSearchReadProjector;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgProblem;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgRequest;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Support\EtagPreconditionGuard;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Support\OpaqueCursorCodec;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class ApiPaginationEtagTokenAndSearchTest extends TestCase
{
    public function test_forward_and_reverse_cursors_keep_ties_in_uuid_order(): void
    {
        $codec = new OpaqueCursorCodec(str_repeat('k', 32));
        $rows = [
            ['sort' => 'a', 'id' => '01'], ['sort' => 'a', 'id' => '02'],
            ['sort' => 'a', 'id' => '03'], ['sort' => 'b', 'id' => '04'], ['sort' => 'b', 'id' => '05'],
        ];
        $key = static fn (array $row): array => [$row['sort'], $row['id']];
        $first = $codec->page(array_slice($rows, 0, 3), 2, 'tenant/users', null, $key);
        $next = $codec->decode($first['meta']['next_cursor'], 'tenant/users');
        self::assertSame(['a', '02', false], $next);
        $second = $codec->page(array_slice($rows, 2, 3), 2, 'tenant/users', $next, $key);
        $third = $codec->page([$rows[4]], 2, 'tenant/users', $codec->decode($second['meta']['next_cursor'], 'tenant/users'), $key);
        self::assertSame($rows, [...$first['data'], ...$second['data'], ...$third['data']]);
        self::assertNull($third['meta']['next_cursor']);
        self::assertFalse($third['meta']['has_more']);
        $previous = $codec->decode($second['meta']['prev_cursor'], 'tenant/users');
        self::assertSame(['a', '03', true], $previous);
        $prior = $codec->page([$rows[1], $rows[0]], 2, 'tenant/users', $previous, $key);
        self::assertSame($first['data'], $prior['data']);
        self::assertNull($prior['meta']['prev_cursor']);
    }

    public function test_database_keyset_query_traverses_equal_sort_values_without_offset(): void
    {
        $db = new SQLiteConnection(new PDO('sqlite::memory:'));
        $db->statement('CREATE TABLE collection_rows (id TEXT PRIMARY KEY, sort_key TEXT NOT NULL)');
        $db->table('collection_rows')->insert([
            ['sort_key' => 'a', 'id' => '01'], ['sort_key' => 'a', 'id' => '02'],
            ['sort_key' => 'a', 'id' => '03'], ['sort_key' => 'b', 'id' => '04'],
        ]);
        $db->enableQueryLog();
        $codec = new OpaqueCursorCodec(str_repeat('k', 32));
        $select = static fn (?array $cursor): array => array_map(
            get_object_vars(...),
            $codec->select($db->table('collection_rows'), 'sort_key', 'id', $cursor, 2),
        );
        $key = static fn (array $row): array => [$row['sort_key'], $row['id']];
        $page = $codec->page($select(null), 2, 'companies', null, $key);
        $cursor = $codec->decode($page['meta']['next_cursor'], 'companies');
        $second = $codec->page($select($cursor), 2, 'companies', $cursor, $key);
        self::assertSame(['01', '02', '03', '04'], array_column([...$page['data'], ...$second['data']], 'id'));
        $previous = $codec->decode($second['meta']['prev_cursor'], 'companies');
        self::assertSame($page['data'], $codec->page($select($previous), 2, 'companies', $previous, $key)['data']);
        foreach ($db->getQueryLog() as $query) {
            self::assertStringNotContainsString('offset', strtolower($query['query']));
        }
    }

    #[DataProvider('invalidCursorModes')]
    public function test_cursor_tampering_or_scope_drift_fails_closed(string $mode): void
    {
        $codec = new OpaqueCursorCodec(str_repeat('k', 32));
        $token = $codec->encode('tenant-one', 'a', '01', false);
        if ($mode === 'tampered') {
            $token[0] = $token[0] === 'A' ? 'B' : 'A';
        } elseif ($mode === 'malformed') {
            $token = '%====';
        }
        $this->expectExceptionMessage('invalid_cursor');
        $codec->decode($token, $mode === 'scope' ? 'tenant-two' : 'tenant-one');
    }

    public static function invalidCursorModes(): iterable
    {
        yield 'tampered' => ['tampered'];
        yield 'malformed' => ['malformed'];
        yield 'different tenant' => ['scope'];
    }

    public function test_limit_is_bounded(): void
    {
        self::assertSame(100, OrgRequest::limit(Request::create('/?limit=100')));
        $this->expectExceptionMessage('validation_failed');
        OrgRequest::limit(Request::create('/?limit=101'));
    }

    public function test_etag_is_canonical_and_advances_when_revision_changes(): void
    {
        $guard = new EtagPreconditionGuard();
        $tag = $guard->tag(2, ["\u{E000}" => 'one', "\u{1F407}" => 'two']);
        $expected = hash('sha256', "{\"\u{1F407}\":\"two\",\"\u{E000}\":\"one\"}");
        self::assertSame('"v2-'.substr($expected, 0, 8).'"', $tag);
        self::assertSame($tag, $guard->tag(2, ["\u{1F407}" => 'two', "\u{E000}" => 'one']));
        self::assertNotSame($tag, $guard->tag(3, ["\u{1F407}" => 'two', "\u{E000}" => 'one']));
        $guard->assertMatch($tag, $tag);
    }

    #[DataProvider('failedMatches')]
    public function test_bad_precondition_returns_a_distinct_problem(?string $header, int $status, string $code): void
    {
        try {
            (new EtagPreconditionGuard())->assertMatch($header, '"v2-00eedc42"');
            self::fail('Write precondition accepted.');
        } catch (OrgProblem $problem) {
            self::assertSame($status, $problem->status);
            self::assertSame($code, $problem->errorCode);
        }
    }

    public static function failedMatches(): iterable
    {
        yield [null, 428, 'precondition_required'];
        yield ['"v1-00eedc42"', 412, 'precondition_failed'];
        yield ['W/"v2-00eedc42"', 412, 'precondition_failed'];
        yield ['*', 412, 'precondition_failed'];
    }

    #[DataProvider('forbiddenAbilities')]
    public function test_pat_cannot_mint_ungranted_or_wildcard_abilities(array $abilities, int $status): void
    {
        try {
            TokenManagementFacade::assertAbilities($abilities, ['org.company.view']);
            self::fail('Untrusted ability accepted.');
        } catch (WireError $problem) {
            self::assertSame($status, $problem->status);
        }
    }

    public static function forbiddenAbilities(): iterable
    {
        yield [['*'], 422];
        yield [['ai.*'], 422];
        yield [['org.member.edit'], 403];
        yield [['org.company.view', 'org.member.edit'], 403];
    }

    public function test_search_projector_drops_hidden_values_and_nested_fields(): void
    {
        $actor = new OrgActorContext('account', 'company', 'scoped', 'user');
        $projector = new NullSearchReadProjector();
        $candidate = [
            'id' => 'user', 'type' => 'user', 'display_name' => 'Alice', 'phone' => 'secret',
            'email' => 'secret', 'salary' => 'secret', 'company_name' => ['inn' => 'secret'],
            'inn' => 'secret', 'passport' => 'secret', 'cost_price' => 'secret', 'margin' => 'secret',
        ];
        self::assertSame(['id' => 'user', 'type' => 'user', 'display_name' => 'Alice'], $projector->projectRead($actor, $candidate));
        self::assertTrue($projector->allowsQueryField('display_name'));
        foreach (['salary', 'phone', 'email', 'inn', 'passport', 'cost_price', 'margin', 'unlisted'] as $field) {
            self::assertFalse($projector->allowsQueryField($field));
        }
        self::assertNull($projector->projectRead($actor, ['id' => 'user', 'type' => 'user', 'display_name' => ['phone' => 'secret']]));
    }
}
