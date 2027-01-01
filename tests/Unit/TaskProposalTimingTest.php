<?php

namespace Tests\Unit;

use App\Module\TaskProposalTiming;
use PHPUnit\Framework\TestCase;

class TaskProposalTimingTest extends TestCase
{
    public function test_interleaved_gates_do_not_contribute_and_unreliable_intervals_are_omitted(): void
    {
        $submission = ['id' => 1, 'kind' => 'solution', 'status' => 'pending', 'action' => 'submitted', 'revision' => 1,
            'created_at' => '2027-01-01T09:00:00Z', 'proposal_snapshot' => ['sha256' => str_repeat('a', 64), 'proposal_id' => 9]];
        $decision = array_replace($submission, ['id' => 3, 'status' => 'rejected', 'action' => 'decision',
            'revision' => 2, 'decided_by' => 1, 'created_at' => '2027-01-01T17:02:00+08:00']);
        $other = ['kind' => 'deployment'];
        $history = TaskProposalTiming::annotate([$decision, $other, $submission]);
        $this->assertSame(['phase' => 'review', 'from_id' => 1, 'seconds' => 120], $history[0]['wait']);
        $this->assertSame($other, $history[1]);
        $this->assertSame($submission, $history[2]);

        foreach ([
            ['created_at' => null], ['created_at' => '2027-01-01T08:59:00Z'], ['revision' => 3],
            ['proposal_snapshot' => null], ['proposal_snapshot' => ['sha256' => str_repeat('a', 64), 'proposal_id' => 10]],
            ['proposal_snapshot' => ['sha256' => str_repeat('b', 64), 'proposal_id' => 9]], ['decided_by' => 0],
        ] as $change) {
            $events = [array_replace($decision, $change), $submission];
            $this->assertSame($events, TaskProposalTiming::annotate($events));
        }
        $next = array_replace($submission, ['revision' => 3, 'id' => 5, 'created_at' => '2027-01-01T12:00:00Z']);
        $events = [$next, ['action' => 'invalidated', 'id' => 4] + $decision, $decision];
        $this->assertSame($events, TaskProposalTiming::annotate($events));
    }
}
