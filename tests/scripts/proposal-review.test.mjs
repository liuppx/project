import assert from 'node:assert/strict';
import test from 'node:test';
import {canRequestResponses, decisionEvidence, feedbackLines, hasSolutionReference, matchesProposal, previousReview, proposalChanges, proposalLines, proposalReady, proposalSummary, proposalText, proposalWaitLabel, returnedFollowUp, solutionReference}
    from '../../resources/assets/js/pages/manage/components/proposalReview.mjs';

test('a returned proposal drafts an editable follow-up from this gate, never another task or an active follow-up', () => {
    const solution = {status: 'rejected', proposal_mode: 'structured', proposal_id: 24, revision: 6,
        proposal_version: '1234567890abcdef', can_link_follow_up: true, evidence: '补充回滚\n明确范围',
        revision_request: {decision_revision: 5, count: 2}};
    const review = {gates: {solution}, permissions: {set_follow_up: true}, next_step: {action: 'revise', owner_ids: [9]}};
    const get = (overrides = {}) => returnedFollowUp({...review, ...overrides}, (label, n) => label.replace('(*)', n));
    const draft = get();
    assert.deepEqual(draft.reference, {proposal_id: 24, gate_revision: 6});
    assert.equal(draft.owner, 9);
    assert.equal(draft.reason, solution.evidence);
    assert.equal(draft.next_action, '逐项回应 2 条退回意见，说明处理结果和依据');
    for (const overrides of [{permissions: {}}, {paused: true}, {follow_up: {}}, {gates: {}}, {next_step: null},
        {next_step: {action: 'reassign_reviewer'}}, ...[{status: 'pending'}, {revision: 0}, {can_link_follow_up: undefined},
            {proposal_mode: 'legacy'}, {evidence: ''}].map(changes => ({gates: {solution: {...solution, ...changes}}}))]) {
        assert.equal(get(overrides), null);
    }
    const blocked = get({next_step: {action: 'unblock', owner_ids: [8, 9]}});
    assert.equal(blocked.owner, null);
    assert.match(blocked.next_action, /先排除阻塞/);
    solution.evidence = '测'.repeat(501);
    solution.revision++;
    assert.equal(draft.reference.gate_revision, 6);
    assert.equal(get().evidence, solution.evidence);
    assert.equal(get().reason, '');
});

test('only a structured rejection with explicit server support offers itemized feedback', () => {
    const proposalSnapshot = {source: 'structured', document: {}, itemized_feedback_available: true};
    const decision = {kind: 'solution', status: 'rejected', proposalSnapshot};
    assert.equal(canRequestResponses(decision), true);
    for (const changes of [{status: 'approved'}, {kind: 'deployment'}, {proposalSnapshot: null},
        ...[{source: 'lifecycle_message'}, {document: null}, {itemized_feedback_available: undefined},
            {itemized_feedback_available: 'true'}].map(snapshot => ({proposalSnapshot: {...proposalSnapshot, ...snapshot}}))]) {
        assert.equal(canRequestResponses({...decision, ...changes}), false);
    }
});

test('feedback validation counts nonempty distinct items and Unicode code points', () => {
    assert.deepEqual(feedbackLines(' 回滚\r\n　\n 第二条 \r第三条'), {count: 3});
    assert.deepEqual(feedbackLines('　\n '), {count: 0, error: 'count'});
    assert.deepEqual(feedbackLines('a\n\n　a '), {count: 2, error: 'duplicate', item: 2});
    assert.deepEqual(feedbackLines('🚀'.repeat(500)), {count: 1});
    assert.deepEqual(feedbackLines('a\n' + '中'.repeat(501)), {count: 2, error: 'length', item: 2});
    const lines = Array.from({length: 13}, (_, i) => String(i));
    assert.deepEqual(feedbackLines(lines.join('\n')), {count: 13, error: 'count'});
    assert.deepEqual(feedbackLines(lines.slice(1).join('\n')), {count: 12});
});

test('round waits distinguish same-second decisions, revision delays and unknown history', () => {
    const translate = (text, ...args) => {
        for (const value of args) text = text.replace('(*)', String(value));
        return text;
    };
    const label = (seconds, phase = 'review') => proposalWaitLabel({phase, seconds}, translate);
    assert.equal(label(0), '提交至决定 · 不到 1 分钟');
    assert.equal(label(60), '提交至决定 · 1 分钟');
    assert.equal(label(3661, 'revision'), '退回至重提 · 1 小时 1 分钟');
    assert.equal(label(90000), '提交至决定 · 1 天 1 小时');
    for (const seconds of [null, -1, '10', undefined, 0.5]) assert.equal(label(seconds), '');
    assert.equal(label(60, 'unexpected'), '');
});

function proposal(version, body) {
    return {
        title: '发布方案', source: 'lifecycle_message', lifecycle_version: version,
        content: body + '\n\n请在方案评审依据中注明 `solution:' + version + '`。\n\n[lifecycle:7:solution:' + version + ']',
    };
}

const first = proposal('a'.repeat(16), '**推荐方案** 小流量上线\n\n**验收标准**\n- 无异常');
const second = proposal('b'.repeat(16), '**推荐方案** 逐步上线\n\n**验收标准**\n- 无异常\n- 可回滚');

test('show the approval opinion without modifying the version-bound audit record', () => {
    const opinion = '已核对灰度范围\n\n回滚预案可执行';
    const evidence = opinion + '\n\nsolution:aaaaaaaaaaaaaaaa';
    const snapshot = {...first, proposal_version: 'c'.repeat(16)};
    const record = Object.freeze({status: 'approved', evidence, proposal_snapshot: snapshot, proposal_version: snapshot.proposal_version});
    assert.equal(decisionEvidence('solution', record), opinion);
    assert.equal(decisionEvidence('solution', {...record, proposal_version: undefined}), opinion);
    assert.equal(record.evidence, evidence);
    assert.equal(hasSolutionReference(opinion), false);
    assert.equal(hasSolutionReference(evidence), true);
    for (const kind of ['deployment', 'acceptance']) assert.equal(decisionEvidence(kind, record), evidence);
    for (const change of [
        {status: 'rejected'}, {status: 'pending'}, {proposal_version: 'd'.repeat(16)}, {proposal_snapshot: null},
        {proposal_snapshot: {...snapshot, source: 'structured'}}, {proposal_snapshot: {...snapshot, source: 'task_description'}},
        {proposal_snapshot: {...snapshot, lifecycle_version: [first.lifecycle_version]}},
        {proposal_snapshot: {...snapshot, lifecycle_version: second.lifecycle_version}},
    ]) assert.equal(decisionEvidence('solution', {...record, ...change}), evidence);
});

test('preserve manual references and ambiguous or incomplete approval evidence verbatim', () => {
    const ref = solutionReference(first);
    for (const evidence of [null, '', ref, '\n\n' + ref, '见 ' + ref, '核对\n' + ref, '核对\n\n' + ref + '\n补充说明',
        '核对\n\n' + solutionReference(second), '核对 ' + ref + '\n\n' + ref, '核对\n\n\n' + ref]) {
        assert.equal(decisionEvidence('solution', {status: 'approved', proposal_snapshot: first, evidence}), evidence);
    }
});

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

const structured = {
    title: '发布方案', source: 'structured', schema_version: 2, proposal_id: 2, sha256: '0'.repeat(64),
    project_id: 6, task_id: 1, summary: '逐步上线',
    document: {
        schema_version: 2, task_binding: {task_id: 1, project_id: 6}, recommendation: '逐步上线',
        flow: ['灰度', '观察'], risks: ['网络中断'], rollback: '切回旧版', estimated_cost: '2 美元',
        design_scope: [{repository: 'org/app', document_paths: ['docs/a.md'], review_required: true}],
    },
};

test('compare structured fields without transport metadata or mistaking unresolved content for unchanged text', () => {
    const after = structuredClone(structured);
    after.document.agent = {models: [{id: 'other'}]};
    after.document.revision_note = '回应上轮意见';
    assert.deepEqual(proposalChanges(structured, after), []);
    after.document.rollback = '超时即切回旧版';
    after.document.flow.push('放量');
    after.document.design_scope[0].review_required = false;
    const changes = proposalChanges(structured, after, {required: '需要', optional: '可选'});
    assert.deepEqual(changes.map(item => item.field), ['flow', 'rollback', 'design_scope']);
    assert.equal(changes[1].removed[0], '切回旧版');
    assert.equal(changes[2].added.at(-1), '可选');
    assert.equal(proposalChanges(structured, {...after, document: null}), null);
    assert.equal(proposalChanges(first, structured)[0].field, 'content');
    assert.equal(proposalSummary(structured), '逐步上线');
    assert.equal(solutionReference(structured), '');
});

test('retain traceable criterion IDs and coverage in structured plans', () => {
    assert.deepEqual(proposalLines([{id: 'AC-1', description: '能够登录'}, '兼容旧版']), ['AC-1 · 能够登录', '兼容旧版']);
    assert.deepEqual(proposalLines([{id: 'T-1', kind: 'e2e', acceptance_criteria: ['AC-1', 'AC-2'],
        expected: '进入首页', repository: 'org/tester', case_id: 'PJ-AUTO-021'}]),
        ['T-1 · e2e · AC-1、AC-2 · 进入首页 · org/tester · PJ-AUTO-021']);
});

test('require an exact task, project and proposal reference when hydrating a historical version', () => {
    const task = {id: 1, project_id: 6};
    const ref = {...structured, document: undefined};
    assert.equal(proposalReady(ref), false);
    assert.equal(proposalReady(first), true);
    assert.equal(matchesProposal(ref, structured, task), true);
    for (const mismatch of [{project_id: 1}, {task_id: 2}, {proposal_id: 1}, {sha256: 'another'},
        {schema_version: 3}, {document: null}, {document: {...structured.document, task_binding: {task_id: 7, project_id: 6}}}]) {
        assert.equal(matchesProposal(ref, {...structured, ...mismatch}, task), false);
    }
});
