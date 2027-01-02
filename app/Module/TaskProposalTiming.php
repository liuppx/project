<?php

namespace App\Module;

/** Measure only complete, consecutive intervals within the visible gate history. */
final class TaskProposalTiming
{
    /** Each group is one task's newest-first history. Never pair different tasks or infer missing starts. */
    public static function summarize(array $groups): array
    {
        $samples = ['review' => [], 'revision' => []];
        $unpaired = 0;
        foreach ($groups as $events) {
            foreach (self::annotate($events) as $event) {
                if (isset($event['wait'])) {
                    $samples[$event['wait']['phase']][] = $event['wait']['seconds'];
                } elseif ($event['kind'] === 'solution' && $event['action'] === 'decision') {
                    $unpaired++;
                }
            }
        }
        $result = ['unpaired_decisions' => $unpaired];
        foreach ($samples as $phase => $values) {
            sort($values, SORT_NUMERIC);
            $count = count($values);
            $middle = intdiv($count, 2);
            $result[$phase] = [
                'count' => $count,
                'median_seconds' => !$count ? null : ($count % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2),
                'max_seconds' => $count ? $values[$count - 1] : null,
            ];
        }
        return $result;
    }

    public static function annotate(array $history): array
    {
        $start = $previous = null;
        // The API returns newest first. Replay this bounded window in log order.
        for ($i = count($history) - 1; $i >= 0; $i--) {
            $event = $history[$i];
            if ($event['kind'] !== 'solution') {
                continue;
            }
            $snapshot = $event['proposal_snapshot'];
            $time = strtotime($event['created_at'] ?? '');
            if ($time === false || $event['revision'] < 1 || $event['action'] === 'invalidated'
                || !is_string($snapshot['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $snapshot['sha256'])) {
                $start = $previous = null;
                continue;
            }
            $event['time'] = $time;
            if ($previous && ($previous['revision'] + 1 !== $event['revision'] || $previous['time'] > $time)) {
                $start = null;
            }
            $previous = $event;
            if ($event['action'] === 'reassigned') {
                // A handoff changes the current assignee's clock, not the start of the review round.
                if ($start && ($start['status'] !== $event['status'] || !self::sameVersion($start, $event))) {
                    $start = null;
                }
                continue;
            }
            $submitted = $event['action'] === 'submitted' && $event['status'] === 'pending';
            $decided = $event['action'] === 'decision' && $event['decided_by'] > 0
                && in_array($event['status'], ['approved', 'rejected'], true);
            if ($start && (($submitted && $start['status'] === 'rejected')
                || ($decided && $start['status'] === 'pending' && self::sameVersion($start, $event)))) {
                $history[$i]['wait'] = [
                    'phase' => $submitted ? 'revision' : 'review',
                    'from_id' => $start['id'],
                    'seconds' => $time - $start['time'],
                ];
            }
            $start = $submitted || ($decided && $event['status'] === 'rejected') ? $event : null;
        }
        return $history;
    }

    private static function sameVersion(array $start, array $end): bool
    {
        $a = $start['proposal_snapshot'];
        $b = $end['proposal_snapshot'];
        return $a['sha256'] === $b['sha256']
            && ($a['proposal_id'] ?? null) === ($b['proposal_id'] ?? null)
            && ($a['source_message_id'] ?? null) === ($b['source_message_id'] ?? null);
    }
}
