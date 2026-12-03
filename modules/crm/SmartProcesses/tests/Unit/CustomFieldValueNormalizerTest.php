<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\CustomFieldDefinition;
use FlexCrm\Modules\SmartProcesses\Domain\Services\CustomFieldValueNormalizer;
use PHPUnit\Framework\TestCase;

final class CustomFieldValueNormalizerTest extends TestCase
{
    private const string COMPANY = '0194f3a0-0102-7000-8000-000000000002';

    private const string UUID_A = '0194f3a0-0200-7000-8000-00000000000a';

    private const string UUID_B = '0194f3a0-0200-7000-8000-00000000000b';

    public function test_normalizes_all_17_types_and_sha256_hash(): void
    {
        $normalizer = new CustomFieldValueNormalizer();

        self::assertCount(17, CustomFieldDefinition::TYPES);

        // 1. text (trimmed + lowercase NFKC + deterministic SHA-256 norm_hash)
        $textDef = $this->def('f_01jtext000001', 'contract_code', 'text', isIndexed: true, isUnique: true);
        $textA = $normalizer->normalize($textDef, '  DOG-2026-АБВ  ');
        $textB = $normalizer->normalize($textDef, 'dog-2026-абв');
        self::assertSame('DOG-2026-АБВ', $textA['canonical_value']);
        self::assertSame('dog-2026-абв', $textA['index_entries'][0]['val_text']);
        self::assertSame($textA['unique_hash_hex'], $textB['unique_hash_hex']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) $textA['unique_hash_hex']);

        // 2. long_text (never indexed)
        $longDef = $this->def('f_01jlong000002', 'notes', 'long_text');
        $longRes = $normalizer->normalize($longDef, '  Extended notes  ');
        self::assertSame('Extended notes', $longRes['canonical_value']);
        self::assertSame([], $longRes['index_entries']);

        // 3. integer
        $intDef = $this->def('f_01jint0000003', 'units', 'integer', isIndexed: true, isUnique: true);
        $intRes = $normalizer->normalize($intDef, 42);
        self::assertSame(42, $intRes['canonical_value']);
        self::assertSame(42, $intRes['index_entries'][0]['val_num']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) $intRes['unique_hash_hex']);

        // 4. decimal_scaled (scale 0..6, exact string without float)
        $decDef = $this->def('f_01jdec0000004', 'margin_rate', 'decimal_scaled', decimalScale: 4, isIndexed: true, isUnique: true);
        $decRes = $normalizer->normalize($decDef, '12.5');
        self::assertSame('12.5000', $decRes['canonical_value']);
        self::assertSame('12.5000', $decRes['index_entries'][0]['val_decimal']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) $decRes['unique_hash_hex']);

        // 5. money (strictly bigint minor units + ISO-4217 char(3), zero float)
        $moneyDef = $this->def('f_01jmon0000005', 'budget', 'money', isIndexed: true, isUnique: true);
        $moneyRes = $normalizer->normalize($moneyDef, ['amount_minor' => 1500050, 'currency' => 'rub']);
        self::assertSame(['amount_minor' => 1500050, 'currency' => 'RUB'], $moneyRes['canonical_value']);
        self::assertSame(1500050, $moneyRes['index_entries'][0]['val_num']);
        self::assertSame('RUB', $moneyRes['index_entries'][0]['currency_code']);
        self::assertSame(
            hash('sha256', 'money:1500050:RUB'),
            $moneyRes['unique_hash_hex'],
        );

        // 6. boolean
        $boolDef = $this->def('f_01jbool000006', 'is_urgent', 'boolean', isIndexed: true);
        $boolRes = $normalizer->normalize($boolDef, true);
        self::assertTrue($boolRes['canonical_value']);
        self::assertTrue($boolRes['index_entries'][0]['val_bool']);

        // 7. date
        $dateDef = $this->def('f_01jdate000007', 'signed_on', 'date', isIndexed: true);
        $dateRes = $normalizer->normalize($dateDef, '2026-05-12');
        self::assertSame('2026-05-12', $dateRes['canonical_value']);
        self::assertSame('2026-05-12T00:00:00+00:00', $dateRes['index_entries'][0]['val_ts']);

        // 8. datetime
        $dtDef = $this->def('f_01jdt00000008', 'scheduled_at', 'datetime', isIndexed: true);
        $dtRes = $normalizer->normalize($dtDef, '2026-05-12T15:30:00+03:00');
        self::assertSame('2026-05-12T12:30:00+00:00', $dtRes['canonical_value']);
        self::assertSame('2026-05-12T12:30:00+00:00', $dtRes['index_entries'][0]['val_ts']);

        // 9. date_range (tstzrange)
        $rangeDef = $this->def('f_01jrange00009', 'warranty_window', 'date_range', isIndexed: true);
        $rangeRes = $normalizer->normalize($rangeDef, ['start' => '2026-06-01', 'end' => '2026-06-30']);
        self::assertSame(
            '[2026-06-01T00:00:00+00:00,2026-06-30T00:00:00+00:00]',
            $rangeRes['index_entries'][0]['val_range'],
        );

        // 10. enum_single
        $enumSDef = $this->def('f_01jenums00010', 'priority', 'enum_single', isIndexed: true, options: [
            ['option_key' => 'low', 'label' => 'Low', 'sort_order' => 0],
            ['option_key' => 'high', 'label' => 'High', 'sort_order' => 1],
        ]);
        $enumSRes = $normalizer->normalize($enumSDef, 'HIGH');
        self::assertSame('high', $enumSRes['canonical_value']);
        self::assertSame('high', $enumSRes['index_entries'][0]['val_text']);

        // 11. enum_multi (with array_ord 0, 1)
        $enumMDef = $this->def('f_01jenumm00011', 'tags', 'enum_multi', isIndexed: true, options: [
            ['option_key' => 'vip', 'label' => 'VIP', 'sort_order' => 0],
            ['option_key' => 'b2b', 'label' => 'B2B', 'sort_order' => 1],
        ]);
        $enumMRes = $normalizer->normalize($enumMDef, ['vip', 'b2b', 'vip']);
        self::assertSame(['vip', 'b2b'], $enumMRes['canonical_value']);
        self::assertCount(2, $enumMRes['index_entries']);
        self::assertSame(0, $enumMRes['index_entries'][0]['array_ord']);
        self::assertSame('vip', $enumMRes['index_entries'][0]['val_text']);
        self::assertSame(1, $enumMRes['index_entries'][1]['array_ord']);
        self::assertSame('b2b', $enumMRes['index_entries'][1]['val_text']);

        // 12. dictionary_ref
        $dictDef = $this->def('f_01jdict000012', 'region', 'dictionary_ref', dictionaryId: self::UUID_B, isIndexed: true);
        $dictRes = $normalizer->normalize($dictDef, self::UUID_A);
        self::assertSame(self::UUID_A, $dictRes['index_entries'][0]['val_uuid']);

        // 13. user_ref
        $userDef = $this->def('f_01juser000013', 'approver', 'user_ref', isIndexed: true);
        self::assertSame(self::UUID_A, $normalizer->normalize($userDef, self::UUID_A)['index_entries'][0]['val_uuid']);

        // 14. department_ref
        $deptDef = $this->def('f_01jdept000014', 'branch', 'department_ref', isIndexed: true);
        self::assertSame(self::UUID_B, $normalizer->normalize($deptDef, self::UUID_B)['index_entries'][0]['val_uuid']);

        // 15. entity_ref (produces reverse custom_field_entity_refs row)
        $entDef = $this->def('f_01jent0000015', 'linked_deal', 'entity_ref', isIndexed: true);
        $entRes = $normalizer->normalize($entDef, ['entity_type' => 'sales.deal', 'entity_id' => self::UUID_A]);
        self::assertSame(self::UUID_A, $entRes['index_entries'][0]['val_uuid']);
        self::assertSame([[
            'field_uid' => 'f_01jent0000015',
            'target_entity_type' => 'sales.deal',
            'target_entity_id' => self::UUID_A,
        ]], $entRes['entity_refs']);

        // 16. vaulter_file (strictly UUID/URN reference, zero inline blobs)
        $fileDef = $this->def('f_01jfile000016', 'signed_pdf', 'vaulter_file', isIndexed: true);
        $fileRes = $normalizer->normalize($fileDef, self::UUID_A);
        self::assertSame('urn:flex:file:'.self::UUID_A, $fileRes['canonical_value']);
        self::assertSame(self::UUID_A, $fileRes['index_entries'][0]['val_uuid']);

        // 17. formula
        $formulaDef = $this->def('f_01jform000017', 'total_calc', 'formula', formulaAst: ['kind' => 'literal', 'value' => 100]);
        $formulaRes = $normalizer->normalize($formulaDef, 100);
        self::assertSame(100, $formulaRes['canonical_value']);
        self::assertSame([], $formulaRes['index_entries']);

        // Negative checks: float rejected on money & decimal; inline data URI rejected on vaulter_file
        try {
            $ignored = $normalizer->normalize($moneyDef, ['amount_minor' => 150.25, 'currency' => 'RUB']);
            self::fail('Money float must be rejected: '.json_encode($ignored));
        } catch (DomainProblem $problem) {
            self::assertSame('smart_process.money_requires_minor_int', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }

        try {
            $ignored = $normalizer->normalize($fileDef, 'data:application/pdf;base64,JVBERi0xLjQ=');
            self::fail('Inline blob must be rejected: '.json_encode($ignored));
        } catch (DomainProblem $problem) {
            self::assertSame('smart_process.vaulter_file_ref_only', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }
    }

    /**
     * @param array<string, mixed>|null $formulaAst
     * @param list<array{option_key: string, label: string, sort_order: int}> $options
     */
    private function def(
        string $uid,
        string $slug,
        string $type,
        ?int $decimalScale = null,
        ?string $dictionaryId = null,
        ?array $formulaAst = null,
        bool $isIndexed = false,
        bool $isUnique = false,
        array $options = [],
    ): CustomFieldDefinition {
        return new CustomFieldDefinition(
            id: self::UUID_A,
            companyId: self::COMPANY,
            entityTypeKey: 'sp.contracts',
            fieldUid: $uid,
            fieldSlug: $slug,
            fieldType: $type,
            decimalScale: $decimalScale,
            dictionaryId: $dictionaryId,
            formulaAst: $formulaAst,
            isIndexed: $isIndexed,
            isUnique: $isUnique,
            options: $options,
        );
    }
}
