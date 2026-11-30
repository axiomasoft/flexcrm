<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Unit;

use FlexChassis\Kernel\Hierarchy\LtreePathCodec;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class LtreePathCodecTest extends TestCase
{
    public function test_encode_decode_depth_parent_leaf_and_append_child(): void
    {
        $encoded = LtreePathCodec::encode(['root_unit', 'sales_eu', 'team_alpha']);

        $this->assertSame('root_unit.sales_eu.team_alpha', $encoded);
        $this->assertSame(['root_unit', 'sales_eu', 'team_alpha'], LtreePathCodec::decode($encoded));
        $this->assertSame(3, LtreePathCodec::depth($encoded));
        $this->assertSame('root_unit.sales_eu', LtreePathCodec::parentPath($encoded));
        $this->assertNull(LtreePathCodec::parentPath('root_unit'));
        $this->assertSame('team_alpha', LtreePathCodec::leafLabel($encoded));
        $this->assertSame(
            'root_unit.sales_eu.team_alpha.squad_1',
            LtreePathCodec::appendChild($encoded, 'squad_1'),
        );
        $this->assertSame('root_unit.sales_eu.*', LtreePathCodec::lqueryDescendants('root_unit.sales_eu'));
    }

    public function test_ancestry_predicates_prevent_false_prefix_matches(): void
    {
        $this->assertTrue(LtreePathCodec::isAncestorOf('a.b', 'a.b'));
        $this->assertTrue(LtreePathCodec::isAncestorOf('a.b', 'a.b.c'));
        $this->assertTrue(LtreePathCodec::isDescendantOf('a.b.c', 'a.b'));

        // Sibling prefix "a.b2" must never match ancestor "a.b"
        $this->assertFalse(LtreePathCodec::isAncestorOf('a.b', 'a.b2'));
        $this->assertFalse(LtreePathCodec::isDescendantOf('a.b2', 'a.b'));
    }

    public function test_reparent_and_rewrite_descendant_paths(): void
    {
        $this->assertSame('target.sub.leaf', LtreePathCodec::reparentPath('old.parent.leaf', 'target.sub'));
        $this->assertSame('leaf', LtreePathCodec::reparentPath('old.parent.leaf', null));

        $this->assertSame(
            'new_root.moved',
            LtreePathCodec::rewriteDescendantPath('old_root.moved', 'old_root.moved', 'new_root.moved'),
        );
        $this->assertSame(
            'new_root.moved.child.grandchild',
            LtreePathCodec::rewriteDescendantPath(
                'old_root.moved.child.grandchild',
                'old_root.moved',
                'new_root.moved',
            ),
        );
    }

    public function test_reparent_rejects_self_and_descendant_cycles(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LtreePathCodec::reparentPath('a.b', 'a.b.c');
    }

    public function test_reparent_rejects_reparent_to_self(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LtreePathCodec::reparentPath('a.b', 'a.b');
    }

    public function test_rewrite_descendant_rejects_outside_subtree(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LtreePathCodec::rewriteDescendantPath('a.other.x', 'a.b', 'a.c');
    }

    public function test_uuid_to_label_formatting(): void
    {
        $label = LtreePathCodec::uuidToLabel('0194F3A0-0001-7000-8000-00000000000A', 'c_');

        $this->assertSame('c_0194f3a000017000800000000000000a', $label);
    }

    public function test_rejects_invalid_labels_dots_and_excess_depth(): void
    {
        try {
            LtreePathCodec::validateLabel('bad-hyphen');
            $this->fail('Expected InvalidArgumentException for hyphenated ltree label.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            LtreePathCodec::decode('a..b');
            $this->fail('Expected InvalidArgumentException for empty ltree segment.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        LtreePathCodec::encode(['n1', 'n2', 'n3', 'n4'], 3);
    }
}
