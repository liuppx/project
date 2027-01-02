import assert from 'node:assert/strict';
import test from 'node:test';
import {sampleDuration, solutionAction, validSolutionWaits} from '../../resources/assets/js/pages/manage/components/solutionWaits.mjs';

const now = '2027-01-02T01:15:00Z';
const translate = (key, ...args) => key.replace(/\(\*\)/g, () => String(args.shift()));

function overview() {
    return {
        view: 'solution_waits', project_id: 0, server_time: now,
        queues: {
            mine: {total: 1, unknown: 1, oldest: null},
            others: {total: 2, unknown: 1, oldest: {
                task_id: 3, project_id: 8, name: '任务', action: 'review', owner_ids: [7],
                waiting_since: now, waiting_seconds: 0,
            }},
        },
        history: {
            limit: 200, events: 4, truncated: false, tasks: 1, unpaired_decisions: 0,
            review: {count: 2, median_seconds: 10.5, max_seconds: 21},
            revision: {count: 1, median_seconds: 0, max_seconds: 0},
        },
    };
}

test('the personal overview only accepts complete cross-project data, including unknown starts', () => {
    const data = overview();
    assert.ok(validSolutionWaits(data));
    for (const broken of [null, {items: []}, {...data, project_id: 8}, {...data, server_time: null},
        {...data, queues: {}}, {...data, history: null}]) assert.equal(validSolutionWaits(broken), false);
    for (const change of [{unknown: 3}, {unknown: 2}, {oldest: null}]) {
        const broken = overview();
        Object.assign(broken.queues.others, change);
        assert.equal(validSolutionWaits(broken), false);
    }
    for (const change of [{owner_ids: []}, {owner_ids: ['7']}, {task_id: 0}, {waiting_seconds: null},
        {action: 'other'}, {waiting_since: 'invalid'}]) {
        const broken = overview();
        Object.assign(broken.queues.others.oldest, change);
        assert.equal(validSolutionWaits(broken), false);
    }
});

test('invalid samples and partial responses never become zero durations', () => {
    const data = overview();
    const history = data.history;
    for (const change of [{truncated: true}, {events: 201}, {tasks: 5}, {unpaired_decisions: 3}, {review: null}]) {
        assert.equal(validSolutionWaits({...data, history: {...history, ...change}}), false);
    }
    for (const change of [{count: 0}, {count: 1}, {median_seconds: null}, {median_seconds: -1},
        {median_seconds: 0.25}, {median_seconds: 22}, {max_seconds: '21'}]) {
        const review = {...history.review, ...change};
        assert.equal(validSolutionWaits({...data, history: {...history, review}}), false);
    }
    history.review = {count: 0, median_seconds: null, max_seconds: null};
    assert.ok(validSolutionWaits(data));
    assert.equal(sampleDuration(null, translate), '—');
    assert.equal(sampleDuration(0, translate), '0 秒');
    assert.equal(sampleDuration(0.5, translate), '0.5 秒');
    assert.equal(sampleDuration(3660, translate), '1 小时 1 分钟');
});

test('the longest wait and the ordinary inbox use the same action for the current handler', () => {
    for (const [action, mine, others] of [
        ['review', '等你审核方案', '等待审核方案'], ['revise', '请按意见修订方案', '等待修订方案'],
        ['submit_solution', '请提交评审方案', '等待提交方案'], ['unblock', '请先解除阻塞', '等待解除阻塞'],
        ['reassign_reviewer', '需更换确认人', '需更换确认人'],
    ]) {
        assert.equal(solutionAction(action, true, translate), mine);
        assert.equal(solutionAction(action, false, translate), others);
    }
});
