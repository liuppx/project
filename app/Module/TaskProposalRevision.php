<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\ProjectTask;

/** The reviewer's lines belong to a particular decision, even after a reassignment. */
final class TaskProposalRevision
{
    private static function lines(string $evidence): array
    {
        $lines = preg_split('/\r\n?|\n/', $evidence);
        $lines = array_map(fn ($line) => preg_replace('/^\s+|\s+$/u', '', $line), $lines);
        $lines = array_values(array_filter($lines, fn ($line) => $line !== ''));
        if (!$lines || count($lines) > 12 || count($lines) !== count(array_unique($lines))
            || max(array_map('mb_strlen', $lines)) > 500) {
            throw new ApiException('每行一条退回意见，请填写 1 至 12 条不同的意见，每条最多 500 字');
        }
        return $lines;
    }

    public static function request(array $decision): array
    {
        if (($decision['proposal_mode'] ?? '') !== 'structured' || empty($decision['proposal_id'])
            || $decision['status'] !== 'rejected') {
            throw new ApiException('只有退回结构化方案时可以要求逐项回应');
        }
        return [
            'proposal_id' => $decision['proposal_id'],
            'decision_revision' => $decision['revision'],
            'count' => count(self::lines($decision['evidence'])),
        ];
    }

    /** Only the full, immutable proposal contains the answers. Keep the gate and logs small. */
    public static function verify(ProjectTask $task, array $gate, array $document): void
    {
        $request = $gate['revision_request'] ?? null;
        $response = $document['revision_response'] ?? null;
        if (!$request) {
            if (array_key_exists('revision_response', $document)) {
                throw new ApiException('逐项回应与本轮退回意见不匹配，请重新读取');
            }
            return;
        }

        if ($gate['status'] === 'rejected') {
            $lines = self::lines($gate['evidence']);
        } else {
            // A second edit while the revision is pending must retain the same reviewer's requests.
            $previous = TaskProposal::detail($task, $gate['proposal_id']);
            $lines = array_column($previous['document']['revision_response']['items'] ?? [], 'request');
        }
        $items = $response['items'] ?? null;
        if (!is_array($response) || count($response) !== 3
            || ($response['proposal_id'] ?? null) !== $request['proposal_id']
            || ($response['decision_revision'] ?? null) !== $request['decision_revision']
            || !is_array($items) || !array_is_list($items) || count($items) !== $request['count']
            || count($lines) !== $request['count'] || !isset($document['revision_note'])) {
            throw new ApiException('请按本轮退回意见逐项回应，并填写修订说明');
        }
        foreach ($items as $index => $item) {
            if (!is_array($item) || count($item) !== 4 || ($item['request'] ?? null) !== $lines[$index]
                || !in_array($item['outcome'] ?? null, ['changed', 'retained'], true)
                || !self::validText($item['response'] ?? null) || !self::validText($item['evidence'] ?? null)) {
                throw new ApiException('请按原顺序保留退回意见，并补齐每项的处理方式、回应和依据', ['item' => $index + 1]);
            }
        }
    }

    private static function validText(mixed $value): bool
    {
        return is_string($value) && preg_match('/\S/u', $value) && mb_strlen($value) <= 1000;
    }
}
