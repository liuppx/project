// Older project clients check the published lifecycle ID in the approval evidence.
export function solutionReference(snapshot) {
    const version = snapshot?.lifecycle_version;
    if (snapshot?.source !== 'lifecycle_message' || typeof version !== 'string' || !/^[a-f0-9]{16}$/.test(version)) return '';
    return 'solution:' + version;
}

export function hasSolutionReference(text) {
    return /\bsolution:[a-f0-9]{16}\b/.test(text);
}

export function canRequestResponses(decision) {
    const snapshot = decision.proposalSnapshot;
    return decision.kind === 'solution' && decision.status === 'rejected' && snapshot?.source === 'structured'
        && snapshot.itemized_feedback_available === true && proposalReady(snapshot);
}

// Build an editable draft from the displayed decision. Keep its revision fixed while the form is open.
export function returnedFollowUp(review, $L) {
    const gate = review.gates?.solution;
    const step = review.next_step;
    if (!review.permissions?.set_follow_up || review.follow_up || review.paused || !step
        || !['revise', 'unblock'].includes(step.action) || gate?.can_link_follow_up !== true
        || gate.status !== 'rejected' || gate.proposal_mode !== 'structured'
        || !Number.isSafeInteger(gate.proposal_id) || gate.proposal_id < 1
        || !Number.isSafeInteger(gate.revision) || gate.revision < 1
        || typeof gate.evidence !== 'string' || !gate.evidence.trim() || !gate.proposal_version) return null;

    const blocked = step.action === 'unblock';
    const count = gate.revision_request?.count;
    const long = gate.evidence.length > 500;
    return {
        reference: {proposal_id: gate.proposal_id, gate_revision: gate.revision},
        version: gate.proposal_version.slice(0, 12),
        evidence: long ? gate.evidence : '',
        owner: step.owner_ids?.length === 1 ? step.owner_ids[0] : null,
        reason: long ? '' : gate.evidence,
        next_action: blocked ? $L('先排除阻塞，再按退回意见修订方案')
            : count ? $L('逐项回应 (*) 条退回意见，说明处理结果和依据', count) : $L('按退回意见修订方案并说明改动'),
        resume_when: blocked ? $L('阻塞已解除，修订方案已提交复审') : $L('修订方案已提交复审'),
    };
}

// Match the API's non-empty lines and count Unicode code points, including supplementary characters.
export function feedbackLines(evidence) {
    const lines = evidence.split(/\r\n?|\n/).map(line => line.replace(/^\p{White_Space}+|\p{White_Space}+$/gu, '')).filter(Boolean);
    const count = lines.length;
    if (count < 1 || count > 12) return {count, error: 'count'};
    const seen = new Set();
    for (const [index, line] of lines.entries()) {
        if (seen.has(line)) return {count, error: 'duplicate', item: index + 1};
        if ([...line].length > 500) return {count, error: 'length', item: index + 1};
        seen.add(line);
    }
    return {count};
}

// Match only the suffix written by the approval form. Keep the audit record intact.
export function decisionEvidence(kind, record) {
    const {evidence, status, proposal_snapshot: snapshot, proposal_version: version} = record;
    if (kind !== 'solution' || status !== 'approved' || typeof evidence !== 'string') return evidence;
    const reference = solutionReference(snapshot);
    if (!reference || (version && version !== snapshot.proposal_version)) return evidence;
    const suffix = '\n\n' + reference;
    if (!evidence.endsWith(suffix)) return evidence;
    const opinion = evidence.slice(0, -suffix.length);
    return opinion && opinion === opinion.trim() && !hasSolutionReference(opinion) ? opinion : evidence;
}

// Only hide the skill's own transport fields. Keep the original snapshot for the audit view.
export function proposalText(snapshot) {
    const text = snapshot.content || '';
    const reference = solutionReference(snapshot);
    if (!reference) return text;
    const marker = /^\[lifecycle:\d+:(solution:[a-f0-9]{16})\]$/;
    return text.split(/\r?\n/).filter(line =>
        line !== '请在方案评审依据中注明 `' + reference + '`。' &&
        line.match(marker)?.[1] !== reference
    ).join('\n').trim();
}

export function proposalSummary(snapshot) {
    if (snapshot.source === 'structured') return snapshot.document?.recommendation || snapshot.summary;
    const body = proposalText(snapshot);
    const recommendation = body.match(/^\*\*推荐方案\*\*[ \t]*(.+)$/m);
    return (recommendation?.[1] || body.replace(/^#+\s*/, '')).slice(0, 600);
}

// The decision advances the gate revision once. A second submission can reuse the same digest.
export function previousReview(history, revision) {
    const prior = history.find(item => item.kind === 'solution' && item.revision < revision
        && (item.action === 'submitted' || item.action === 'decision'));
    return prior?.proposal_snapshot ? prior : null;
}

// Keep separate changes separate. For unusually large documents compare the whole block.
export function proposalChanges(before, after, labels = {}) {
    if (before.source === 'structured' || after.source === 'structured') {
        if (!proposalReady(before) || !proposalReady(after)) return null;
        const left = sections(before, labels);
        const right = sections(after, labels);
        return [...new Set([...Object.keys(left), ...Object.keys(right)])].flatMap(field => {
            const removed = left[field] || [];
            const added = right[field] || [];
            return JSON.stringify(removed) === JSON.stringify(added) ? [] : [{field, removed, added}];
        });
    }
    const lines = snapshot => [snapshot.title, ...proposalText(snapshot).split(/\r?\n/)];
    const left = lines(before);
    const right = lines(after);
    if (left.length * right.length > 250000) {
        return left.join('\n') === right.join('\n') ? [] : [{removed: left, added: right}];
    }
    const lengths = Array.from({length: left.length + 1}, () => new Uint32Array(right.length + 1));
    for (let i = left.length - 1; i >= 0; i--) {
        for (let j = right.length - 1; j >= 0; j--) {
            lengths[i][j] = left[i] === right[j] ? 1 + lengths[i + 1][j + 1]
                : Math.max(lengths[i + 1][j], lengths[i][j + 1]);
        }
    }
    const changes = [];
    let block;
    for (let i = 0, j = 0; i < left.length || j < right.length;) {
        if (left[i] === right[j]) {
            i++;
            j++;
            block = null;
            continue;
        }
        if (!block) {
            block = {removed: [], added: []};
            changes.push(block);
        }
        if (j === right.length || (i < left.length && lengths[i + 1][j] >= lengths[i][j + 1])) {
            block.removed.push(left[i++]);
        } else {
            block.added.push(right[j++]);
        }
    }
    return changes;
}

export function proposalReady(snapshot) {
    return snapshot?.source !== 'structured' || !!snapshot.document;
}

export function proposalDuration(seconds, $L) {
    const minutes = Math.floor(seconds / 60);
    if (minutes >= 1440) return $L('(*) 天 (*) 小时', Math.floor(minutes / 1440), Math.floor(minutes / 60) % 24);
    if (minutes >= 60) return $L('(*) 小时 (*) 分钟', Math.floor(minutes / 60), minutes % 60);
    return minutes > 0 ? $L('(*) 分钟', minutes) : $L('不到 1 分钟');
}

export function proposalWaitLabel(wait, $L) {
    if (!Number.isSafeInteger(wait?.seconds) || wait.seconds < 0) return '';
    const duration = proposalDuration(wait.seconds, $L);
    if (wait.phase === 'review') return $L('提交至决定 · (*)', duration);
    if (wait.phase === 'revision') return $L('退回至重提 · (*)', duration);
    return '';
}

// A late or mismatched response must never be used to render another task's decision.
export function matchesProposal(snapshot, detail, task) {
    return detail?.source === 'structured' && detail.schema_version === 2
        && detail.task_id === Number(task.id) && detail.project_id === Number(task.project_id)
        && detail.proposal_id === snapshot.proposal_id && detail.sha256 === snapshot.sha256
        && detail.document?.schema_version === 2
        && detail.document.task_binding?.task_id === detail.task_id
        && detail.document.task_binding?.project_id === detail.project_id;
}

export function proposalLines(items) {
    return [].concat(items).map(item => {
        if (typeof item === 'string') return item;
        const join = (value, separator) => Array.isArray(value) ? value.join(separator) : value;
        return [item.id, item.name, item.option, item.tradeoffs, item.reason, item.description, item.kind,
            join(item.acceptance_criteria, '、'), item.expected, item.repository, item.case_id, item.location,
            join(item.command, ' ')].filter(Boolean).join(' · ');
    });
}

function sections(snapshot, labels) {
    const result = {title: [snapshot.title]};
    if (snapshot.source !== 'structured') return {...result, content: [proposalText(snapshot)]};
    const doc = snapshot.document;
    for (const key of ['recommendation', 'background', 'estimated_time', 'estimated_cost', 'flow',
        'change_scope', 'risks', 'rollback', 'acceptance_criteria', 'options', 'comparison', 'test_plan',
        'document_url', 'next_step', 'summary', 'decision_points', 'documentation_impact', 'rollout']) {
        if (doc[key]) result[key] = proposalLines(doc[key]);
    }
    result.design_scope = doc.design_scope.flatMap(scope => [
        scope.repository,
        ...['document_roots', 'document_paths', 'index_paths', 'required_checks']
            .flatMap(key => (scope[key] || []).map(line => (labels[key] || key) + ' · ' + line)),
        scope.review_required ? labels.required || 'required' : labels.optional || 'optional',
    ]);
    return result;
}
