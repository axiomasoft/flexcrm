<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Contract;

use Billium\Platform\Data\Accounting\AccountingFactCategory;
use Billium\Platform\Data\Accounting\AccountingFactKind;
use Billium\Platform\Data\Accounting\AccountingSourceRecord;
use Billium\Platform\Internal\Accounting\AccountingFactMapper;
use DateTimeImmutable;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\SaasBilling\Infrastructure\Accounting\BilliumAccountingMapperAdapter;
use FlexCrm\Modules\SaasBilling\Domain\Accounting\SourceFactRefGenerator;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

final class AiFinaAccountingFactDeterminismTest extends TestCase
{
    public function test_all_ten_native_facts_match_the_published_vectors_and_schema(): void
    {
        $golden = [
            'payment.captured' => 'd852df359fbb23ea3ad6c2dfdd58284e',
            'refund.succeeded' => 'bb4143520e44a2ef45787864261b637b',
            'invoice.issued' => '464b15adfa644b808b5afa5d1696e210',
            'credit_note.issued' => '87e5341c0f4f8f6c3edd7eb96c526c6d',
            'write_off.recorded' => 'c24b66ba005a875260a3de77f2bb4a29',
            'allocation.applied' => '588f55db423c17d3a0e2974df2790cab',
            'allocation.reversed' => 'd61cc52cf7aafc9c4e7a9c0c874ffc06',
            'exposure.over_refund' => '5333e2f2079c1cc49fd6f564b1474665',
            'exposure.over_capture' => 'd3c92fbd9b1da137344ed885b6b9eb07',
            'exposure.discrepancy' => 'd5cf6d7fe45120844cb8bbd64f094373',
        ];
        $native = new AccountingFactMapper();
        $mapper = new BilliumAccountingMapperAdapter($native, new SourceFactRefGenerator(new JcsCanonicalizer()));
        $validator = new Validator();
        $schema = (string) file_get_contents(dirname(__DIR__, 5).'/contracts/central/aifina-accounting-fact.v1.schema.json');
        $refs = $categories = [];
        $i = 501;
        foreach ($golden as $kind => $hash) {
            $id = sprintf('0194f3a4-0000-7000-8000-%012d', $i++);
            $posting = $kind === 'allocation.reversed' ? 2 : 1;
            $record = new AccountingSourceRecord(
                'accounting.source.v1', $kind, 'inst:flexcrm-ru-01', 'seller:ooo-flexcrm', 'prod',
                'ledger:core', $id, $posting, new DateTimeImmutable('2026-11-19T12:00:00Z'), self::payload($kind),
            );
            $resolve = static fn (string $ref): string => $refs[$ref];
            $dto = $mapper->map($record, $id, $posting, $resolve);
            self::assertNotNull($dto, $kind);
            $fact = $dto->toArray();
            self::assertSame('billium.accounting.fact.v1', $fact['schema']);
            self::assertSame('fact:'.$kind.':'.$hash, $fact['sourceFactRef']);
            self::assertSame('100', $fact['money']['minor']);
            self::assertSame($fact, $mapper->map($record, $id, $posting, $resolve)?->toArray());
            self::assertTrue($validator->validate(json_decode(json_encode($fact, JSON_THROW_ON_ERROR)), $schema)->isValid(), $kind);
            $bad = $fact;
            $bad['money']['minor'] = 0.25;
            self::assertFalse($validator->validate(json_decode(json_encode($bad, JSON_THROW_ON_ERROR)), $schema)->isValid());
            $bad['money']['minor'] = '0';
            self::assertFalse($validator->validate(json_decode(json_encode($bad, JSON_THROW_ON_ERROR)), $schema)->isValid());
            $refs[$dto->nativeRef()] = $dto->sourceFactRef;
            $categories[] = $fact['category'];
        }

        self::assertEqualsCanonicalizing(array_column(AccountingFactKind::cases(), 'value'), array_keys($golden));
        self::assertEqualsCanonicalizing(array_column(AccountingFactCategory::cases(), 'value'), array_values(array_unique($categories)));
    }

    private static function payload(string $kind): array
    {
        $common = ['amount_minor' => 100, 'currency' => 'RUB'];
        return match ($kind) {
            'payment.captured', 'refund.succeeded' => [
                'status' => 'succeeded',
                'providerAccountRef' => 'merchant-account',
                'providerEffectRef' => $kind,
                'effectMoney' => ['amount' => '1.00', 'currency' => 'RUB'],
            ],
            'invoice.issued' => $common + ['invoice_ref' => 'invoice-1'],
            'credit_note.issued' => $common + ['credit_note_ref' => 'note-1'],
            'write_off.recorded' => $common + ['write_off_ref' => 'writeoff-1'],
            'allocation.applied' => $common + ['receipt_ref' => 'allocation-1'],
            'allocation.reversed' => $common + ['receipt_ref' => 'reversal-1', 'reverses_receipt_ref' => 'allocation-1'],
            default => $common + ['contributingEffects' => [
                ['providerEffectRef' => 'effect-1', 'revision' => 1, 'digest' => 'sha256:'.str_repeat('a', 64)],
            ]],
        };
    }
}
