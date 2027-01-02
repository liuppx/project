import assert from 'node:assert/strict';
import test from 'node:test';
import {isDecisionReceipt, validReviewQueue} from '../../resources/assets/js/pages/manage/components/reviewQueue.mjs';

function response() {
    const gate = {status: 'pending', revision: 3, reviewer_id: 8, can_approve: true, proposal_snapshot: {source: 'structured'}};
    return {
        view: 'review_queue', project_id: 0, current_task_id: 10, current_pending: false, remaining: 1,
        next: {
            review: {task_id: 11, project_id: 2, revision: 5, risk: {}, permissions: {}, evidence: {}, gates: {solution: gate}},
            budget: {usage: {}},
        },
    };
}

test('a continuation requires a successful decision for the current task', () => {
    for (const kind of ['solution', 'deployment', 'acceptance']) {
        for (const status of ['approved', 'rejected']) assert.ok(isDecisionReceipt({taskId: 10, kind, status}, 10));
    }
    for (const receipt of [null, undefined, {}, {taskId: 10, kind: 'solution', status: 'pending'},
        {taskId: 10, kind: 'other', status: 'approved'}, {taskId: 20, kind: 'solution', status: 'approved'}]) {
        assert.equal(isDecisionReceipt(receipt, 10), false);
    }
});

test('count-only reads never select a task and a queue may empty between requests', () => {
    const queue = {...response(), next: null, current_pending: true};
    assert.ok(validReviewQueue(queue, 10, 8, false));
    assert.ok(validReviewQueue({...queue, remaining: 0}, 10, 8, true));
    assert.equal(validReviewQueue(queue, 10, 8, true), false);
    assert.equal(validReviewQueue(response(), 10, 8, false), false);
    for (const change of [{view: undefined}, {current_task_id: 1}, {project_id: 2}, {remaining: -1},
        {remaining: '1'}, {current_pending: null}, {remaining: 0}]) {
        assert.equal(validReviewQueue({...response(), ...change}, 10, 8, true), false);
    }
});

test('a live assignment is required even when the viewer has manager approval rights', () => {
    assert.ok(validReviewQueue(response(), 10, 8, true));
    for (const change of [{task_id: 10}, {task_id: '11'}, {project_id: -1}, {state: 'cancelled'}, {paused: true},
        {state: 'completed'}, {permissions: null}, {gates: {}}, {revision: 0}]) {
        const data = response();
        Object.assign(data.next.review, change);
        assert.equal(validReviewQueue(data, 10, 8, true), false);
    }
    for (const change of [{reviewer_id: 9}, {revision: 0}, {status: 'approved'}, {can_approve: false},
        {blocker: 'workflow'}, {needs_reassignment: true}, {proposal_snapshot: null}]) {
        const data = response();
        Object.assign(data.next.review.gates.solution, change);
        assert.equal(validReviewQueue(data, 10, 8, true), false);
    }
    const data = response();
    data.next.review.gates = {deployment: {...data.next.review.gates.solution, proposal_snapshot: null}};
    assert.ok(validReviewQueue(data, 10, 8, true));
});
