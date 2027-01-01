import assert from 'node:assert/strict';
import test from 'node:test';
import {previousReview, proposalChanges, proposalSummary, proposalText, solutionReference}
    from '../../resources/assets/js/pages/manage/components/proposalReview.mjs';

function proposal(version, body) {
    return {
        title: '发布方案', source: 'lifecycle_message', lifecycle_version: version,
        content: body + '\n\n请在方案评审依据中注明 `solution:' + version + '`。\n\n[lifecycle:7:solution:' + version + ']',
    };
}

const first = proposal('a'.repeat(16), '**推荐方案** 小流量上线\n\n**验收标准**\n- 无异常');
const second = proposal('b'.repeat(16), '**推荐方案** 逐步上线\n\n**验收标准**\n- 无异常\n- 可回滚');

test('render the recommendation and hide only the matching transport fields', () => {
    assert.equal(proposalSummary(first), '小流量上线');
    assert.equal(proposalText(first), '**推荐方案** 小流量上线\n\n**验收标准**\n- 无异常');
    assert.equal(solutionReference(first), 'solution:aaaaaaaaaaaaaaaa');
    const fallback = {...first, source: 'task_description'};
    assert.equal(proposalText(fallback), first.content);
    assert.equal(solutionReference(fallback), '');
    assert.equal(solutionReference(null), '');
    assert.match(first.content, /lifecycle:7:solution:/);
});

test('compare title and independent changes without treating a new marker as a body change', () => {
    assert.deepEqual(proposalChanges(first, second), [
        {removed: ['**推荐方案** 小流量上线'], added: ['**推荐方案** 逐步上线']},
        {removed: [], added: ['- 可回滚']},
    ]);
    const reissued = proposal('c'.repeat(16), proposalText(first));
    assert.deepEqual(proposalChanges(first, reissued), []);
    assert.deepEqual(proposalChanges(first, {...reissued, title: '修订方案'}), [
        {removed: ['发布方案'], added: ['修订方案']},
    ]);
    assert.equal(proposalChanges(first, {title: first.title, content: ''}).length, 2);
});

test('pick the preceding round, including identical resubmissions, and never backfill a legacy decision', () => {
    const event = {kind: 'solution', action: 'decision', revision: 2, status: 'rejected', proposal_snapshot: first};
    const entries = [
        {...event, revision: 4, status: 'approved'},
        {...event, revision: 3, action: 'submitted'},
        {...event, kind: 'deployment'},
        event,
        {...event, revision: 1, action: 'submitted'},
    ];
    assert.equal(previousReview(entries, 3), event);
    assert.equal(previousReview(entries, 1), null);
    assert.equal(previousReview([{...event, proposal_snapshot: null}, ...entries], 3), null);
    assert.equal(previousReview([{...event, action: 'invalidated', revision: 3}, event], 4), event);
});

test('bound work on many lines and keep complete text available', () => {
    const large = {title: '方案', content: 'a\n'.repeat(600)};
    assert.deepEqual(proposalChanges(large, large), []);
    const changed = proposalChanges(large, {...large, content: large.content + '最后一项'});
    assert.equal(changed.length, 1);
    assert.equal(changed[0].added.at(-1), '最后一项');
});
