// Older project clients check the published lifecycle ID in the approval evidence.
export function solutionReference(snapshot) {
    const version = snapshot?.lifecycle_version;
    if (snapshot?.source !== 'lifecycle_message' || !/^[a-f0-9]{16}$/.test(version)) return '';
    return 'solution:' + version;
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
    const body = proposalText(snapshot);
    const recommendation = body.match(/^\*\*推荐方案\*\*[ \t]*(.+)$/m);
    return (recommendation?.[1] || body.replace(/^#+\s*/, '')).slice(0, 600);
}

// The decision advances the gate revision once. A second submission can reuse the same digest.
export function previousReview(history, revision) {
    const prior = history.find(item => item.kind === 'solution' && item.revision < revision
        && item.action !== 'invalidated');
    return prior?.proposal_snapshot ? prior : null;
}

// Keep separate changes separate. For unusually large documents compare the whole block.
export function proposalChanges(before, after) {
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
