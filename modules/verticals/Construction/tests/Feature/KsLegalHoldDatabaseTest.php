<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Feature;

use FlexCrm\Verticals\Construction\Tests\Security\ConstructionDatabaseTest;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/../Security/SubcontractorFourContourIsolationTest.php';

#[Group('construction-db')]
final class KsLegalHoldDatabaseTest extends ConstructionDatabaseTest
{
    public function testSignedBundleAndApprovedEstimateAreImmutable(): void
    {
        $db = $this->connection();
        $fixture = $this->fixture($db);
        $act = $this->act($db, $fixture, kind: 'ks2_ks3_bundle');
        $this->transition($db, $act, 'in_review');
        $this->transition($db, $act, 'pending_sign');
        $this->rejects('55000', 'CNS_LEGAL_HOLD_402FZ', fn () => $this->transition($db, $act, 'signed_locked'));
        $this->lock($db, $act);
        $this->rejects('55000', 'CNS_KS_ACT_IMMUTABLE', fn () => $this->sql($db,
            "UPDATE cns_ks_acts SET act_number = 'tamper' WHERE id = ?", [$act]));
        $this->transition($db, $act, 'sent_edo');
        $this->transition($db, $act, 'rejected');
        $this->rejects('55000', 'CNS_LEGAL_HOLD_402FZ', fn () => $this->sql($db,
            'DELETE FROM cns_ks_acts WHERE id = ?', [$act]));
        $this->sql($db, "UPDATE cns_object_estimates SET status = 'approved_immutable', legal_hold_id = gen_random_uuid() WHERE id = ?", [$fixture[2]]);
        $this->rejects('55000', 'CNS_ESTIMATE_IMMUTABLE', fn () => $this->sql($db,
            'UPDATE cns_object_estimate_items SET qty = 200 WHERE id = ?', [$fixture[3]]));
        $this->rejects('55000', 'CNS_LEGAL_HOLD_402FZ', fn () => $this->sql($db,
            'DELETE FROM cns_object_estimates WHERE id = ?', [$fixture[2]]));
    }
}
