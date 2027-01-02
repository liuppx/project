const kinds = ['solution', 'deployment', 'acceptance'];
const positive = value => Number.isSafeInteger(value) && value > 0;

export function isDecisionReceipt(value, current) {
    return positive(current) && value?.taskId === current && kinds.includes(value.kind)
        && ['approved', 'rejected'].includes(value.status);
}

// The personal queue spans projects. Do not accept a regular list, a stale task,
// or a manager's ability to approve on someone else's behalf as the next assignment.
export function validReviewQueue(data, current, userId, open) {
    if (data?.view !== 'review_queue' || data.project_id !== 0 || data.current_task_id !== current
        || !positive(current) || !positive(userId) || typeof data.current_pending !== 'boolean'
        || !Number.isSafeInteger(data.remaining) || data.remaining < 0) return false;
    if (!open || data.remaining === 0) return data.next === null;
    const review = data.next?.review;
    if (!positive(review?.task_id) || review.task_id === current || !positive(review.project_id)
        || !positive(review.revision) || review.paused || ['cancelled', 'completed'].includes(review.state)
        || !review.risk || !review.permissions || !review.evidence || !data.next.budget) return false;
    return kinds.some(kind => {
        const gate = review.gates?.[kind];
        return gate?.status === 'pending' && gate.reviewer_id === userId && gate.can_approve === true
            && positive(gate.revision) && !gate.blocker && !gate.needs_reassignment
            && (kind !== 'solution' || !!gate.proposal_snapshot);
    });
}
