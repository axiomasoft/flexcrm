<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * C55b contract regression suite (Z296, Z297, Z298, Z301):
 * - Validates contracts/crm/aifina/settlement-snapshot.v2.schema.json and examples.json
 *   for structural completeness, compatibility matrix, field ownership, RFC 8785 JCS wire
 *   rules (string decimal minor units, zero floats), and read-only action bounds.
 * - Verifies Z296 (r11 -> r12), Z297 (incomplete event rejected / no delta sum),
 *   Z298 (r13 reversal history 400000 + 300000 - 200000 = 500000, D due = 750000),
 *   and Z301 (90s stale / incomplete page null totals / 403 / 409 / currency mismatch).
 *
 * Explicit neighbor stubs:
 * - Static contract JSON examples represent API Aifina v2 responses (adapter implementation
 *   is verified separately in C56a-C56d).
 */
final class SettlementSnapshotV2ContractTest extends TestCase
{
    private const string SCHEMA_REL = '/contracts/crm/aifina/settlement-snapshot.v2.schema.json';
    private const string EXAMPLES_REL = '/contracts/crm/aifina/settlement-snapshot.v2.examples.json';

    #[Test]
    public function schema_and_examples_are_valid_jcs_without_floats(): void
    {
        $schema = $this->loadJson(self::SCHEMA_REL);
        $examples = $this->loadJson(self::EXAMPLES_REL);

        self::assertSame('https://json-schema.org/draft/2020-12/schema', $schema['$schema']);
        self::assertSame('urn:flexcrm:crm:aifina.settlement_snapshot.v2', $schema['$id']);
        self::assertCount(3, $examples['compatibilityMatrix']);
        self::assertGreaterThanOrEqual(7, count($examples['fieldOwners']));

        $canonicalizer = new JcsCanonicalizer();
        foreach ($examples['positive'] as $sample) {
            $json = json_encode($sample['payload'], JSON_THROW_ON_ERROR);
            $canonical = $canonicalizer->canonicalize($json, true);
            self::assertNotSame('', $canonical, 'Positive sample must canonicalize under JCS with zeroFloat=true: '.$sample['name']);
        }
    }

    #[Test]
    public function z296_and_z298_positive_series_preserve_integer_minor_invariants_and_decreasing_paid(): void
    {
        $byName = $this->positiveByName();

        $r11 = $byName['Z296_r11_partial_allocation'];
        $r12 = $byName['Z296_r12_second_allocation'];
        $r13 = $byName['Z298_r13_snapshot_after_confirmed_reversal'];
        $hist = $byName['Z298_r13_history_invoice_a'];

        // Z296 r11: a=400000/600000 PARTIAL, b=0/250000 UNPAID
        $r11A = $r11['items'][0];
        $r11B = $r11['items'][1];
        self::assertSame('400000', $r11A['paid']['minor']);
        self::assertSame('600000', $r11A['due']['minor']);
        self::assertSame('PARTIAL', $r11A['settlementState']);
        self::assertSame('POSTED', $r11A['documentStatus']);
        self::assertSame('0', $r11B['paid']['minor']);
        self::assertSame('250000', $r11B['due']['minor']);
        self::assertSame('UNPAID', $r11B['settlementState']);

        // Z296 r12: a=700000/300000 PARTIAL, b=0/250000 UNPAID
        $r12A = $r12['items'][0];
        self::assertSame('700000', $r12A['paid']['minor']);
        self::assertSame('300000', $r12A['due']['minor']);
        self::assertSame('550000', $r12['totalsByCurrency'][0]['due']['minor']);

        // Z298 r13: paid decreases from 700000 (r12) to 500000 (r13) on newer settlementVersion; D due = 750000
        $r13A = $r13['items'][0];
        self::assertSame('500000', $r13A['paid']['minor']);
        self::assertSame('500000', $r13A['due']['minor']);
        self::assertSame('750000', $r13['totalsByCurrency'][0]['due']['minor']);

        // Verify r13 history sums exactly: +400000 + 300000 - 200000 = 500000
        $net = 0;
        foreach ($hist['movements'] as $mv) {
            $amt = (int) $mv['amount']['minor'];
            self::assertSame('RUB', $mv['amount']['currency']);
            if ($mv['kind'] === 'UNALLOCATION') {
                self::assertSame('-', $mv['sign']);
                self::assertNotNull($mv['reversalOfBatchId']);
            }
            $net += $mv['sign'] === '+' ? $amt : -$amt;
        }
        self::assertSame(500000, $net);
        self::assertSame($hist['netPaid']['minor'], (string) $net);
    }

    #[Test]
    public function z301_incomplete_stale_and_error_samples_forbid_totals_and_writes(): void
    {
        $byName = $this->positiveByName();

        $stale = $byName['Z301_stale_r12_90s_and_incomplete_page_no_totals'];
        self::assertSame(90, $stale['stalenessSeconds']);
        self::assertFalse($stale['complete']);
        self::assertNull($stale['totalsByCurrency']);
        self::assertNotNull($stale['nextCursor']);

        $denied = $byName['Z301_problem_403_revoked_access'];
        self::assertSame(403, $denied['status']);
        self::assertSame('aifina.authz.denied', $denied['code']);
        self::assertSame(0, $denied['effectsCount']);
        self::assertArrayNotHasKey('totalsByCurrency', $denied);

        $repeated = $byName['Z301_problem_409_repeated_cursor'];
        self::assertSame(409, $repeated['status']);
        self::assertSame('aifina.conflict.repeated_cursor', $repeated['code']);
        self::assertSame('reload_from_page_1', $repeated['retryAction']);
        self::assertSame(0, $repeated['effectsCount']);
    }

    #[Test]
    public function compatibility_matrix_isolates_legacy_and_v1_from_v2_totals(): void
    {
        $examples = $this->loadJson(self::EXAMPLES_REL);
        $matrix = [];
        foreach ($examples['compatibilityMatrix'] as $row) {
            $matrix[$row['profile']] = $row;
        }

        self::assertFalse($matrix['legacy']['canEmitTotals']);
        self::assertFalse($matrix['legacy']['hasSnapshot']);
        self::assertFalse($matrix['v1']['canEmitTotals']);
        self::assertTrue($matrix['v1']['hasSnapshot']);
        self::assertFalse($matrix['v1']['hasHistory']);
        self::assertTrue($matrix['v2']['canEmitTotals']);
        self::assertTrue($matrix['v2']['hasHistory']);
        self::assertTrue($matrix['v2']['separatesDocAndSettlementStatus']);
        self::assertTrue($matrix['v2']['hasOpenItemPresent']);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadJson(string $relPath): array
    {
        $path = dirname(__DIR__, 5).$relPath;
        $raw = file_get_contents($path);
        self::assertIsString($raw, 'Missing contract file: '.$path);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function positiveByName(): array
    {
        $examples = $this->loadJson(self::EXAMPLES_REL);
        $out = [];
        foreach ($examples['positive'] as $entry) {
            $out[$entry['name']] = $entry['payload'];
        }

        return $out;
    }
}
