<?php

namespace Tetranyble\Kinship\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tetranyble\Kinship\Duties\DutyRules;

class DutyActorsTest extends TestCase
{
    public function test_all_participants_are_excluded_and_scalar_ids_remain_supported(): void
    {
        $rules = new DutyRules([], ['approve' => ['distinct_from' => ['requested', 'reviewed', 'verified']]]);
        $history = ['requested' => 501, 'reviewed' => [502, 504, 506], 'verified' => [507, 508]];
        foreach ([501, 502, 504, 506, 507, 508, '506'] as $actor) {
            $this->assertFalse($rules->distinct('approve', $actor, $history));
        }
        $this->assertTrue($rules->distinct('approve', 503, $history));
    }

    public function test_required_history_fails_closed_for_empty_or_malformed_actor_lists(): void
    {
        $rules = new DutyRules([], ['approve' => ['distinct_from' => ['reviewed']]]);
        foreach ([null, [], [null], [false], [''], [' '], [' 503'], [2.5], [[502]], ['id' => 502]] as $invalid) {
            $this->assertFalse($rules->distinct('approve', 503, ['reviewed' => $invalid]));
        }
        $this->assertFalse($rules->distinct('approve', 503, []));
        $this->assertTrue($rules->distinct('approve', 503, ['reviewed' => [502, '502']]));
    }
}
