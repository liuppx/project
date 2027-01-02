import {proposalDuration} from './proposalReview.mjs';

export function solutionAction(action, mine, $L) {
    switch (action) {
        case 'review': return mine ? $L('等你审核方案') : $L('等待审核方案');
        case 'revise': return mine ? $L('请按意见修订方案') : $L('等待修订方案');
        case 'submit_solution': return mine ? $L('请提交评审方案') : $L('等待提交方案');
        case 'reassign_reviewer': return $L('需更换确认人');
        case 'check_pause': return $L('请先核对暂停原因');
        case 'unblock': return mine ? $L('请先解除阻塞') : $L('等待解除阻塞');
        default: return $L('方案评审');
    }
}

const count = value => Number.isSafeInteger(value) && value >= 0;
const positive = value => count(value) && value > 0;
const instant = value => typeof value === 'string' && Number.isFinite(Date.parse(value));

function validQueue(queue) {
    if (!count(queue?.total) || !count(queue.unknown) || queue.unknown > queue.total) return false;
    const item = queue.oldest;
    if (queue.total === queue.unknown) return item === null;
    return positive(item?.task_id) && positive(item.project_id) && typeof item.name === 'string'
        && ['review', 'revise', 'submit_solution', 'reassign_reviewer', 'unblock'].includes(item.action)
        && Array.isArray(item.owner_ids) && item.owner_ids.length > 0 && item.owner_ids.every(positive)
        && instant(item.waiting_since) && count(item.waiting_seconds);
}

function validSample(sample) {
    if (!count(sample?.count)) return false;
    const {median_seconds: median, max_seconds: max} = sample;
    if (!sample.count) return median === null && max === null;
    return count(max) && typeof median === 'number' && count(median * 2) && median <= max
        && (sample.count % 2 === 0 || count(median)) && (sample.count !== 1 || median === max);
}

// An older server can answer a view it doesn't support with an ordinary workbench page.
export function validSolutionWaits(data) {
    const history = data?.history;
    return data?.view === 'solution_waits' && data.project_id === 0 && instant(data.server_time)
        && validQueue(data.queues?.mine) && validQueue(data.queues.others)
        && positive(history?.limit) && count(history.events) && history.events <= history.limit
        && typeof history.truncated === 'boolean' && (!history.truncated || history.events === history.limit)
        && count(history.tasks) && history.tasks <= history.events && count(history.unpaired_decisions)
        && validSample(history.review) && validSample(history.revision)
        && history.review.count + history.revision.count + history.unpaired_decisions <= history.events;
}

export function sampleDuration(seconds, $L) {
    if (seconds == null) return '—';
    if (seconds < 60) return $L('(*) 秒', seconds);
    return proposalDuration(seconds, $L);
}
