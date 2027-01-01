// Coalesce one render pass per store. No card or document survives the request in a shared cache.
const pending = new WeakMap();

export async function readProposalAlert(store, id, open = false) {
    const user = store.state.userId;
    const messageId = Number(id);
    if (!user || !Number.isSafeInteger(messageId) || messageId < 1) return null;
    let batch = open ? null : pending.get(store);
    if (!batch || batch.user !== user || batch.ids.size === 20) {
        batch = {user, ids: new Set()};
        if (!open) pending.set(store, batch);
        batch.response = Promise.resolve().then(async () => {
            if (pending.get(store) === batch) pending.delete(store);
            if (store.state.userId !== user) return [];
            const {data} = await store.dispatch('call', {
                url: 'project/gates/alerts',
                data: {message_ids: [...batch.ids].join(','), open: open ? '1' : '0'},
            });
            return data;
        });
    }
    batch.ids.add(messageId);
    const cards = await batch.response;
    if (store.state.userId !== user) return null;
    const card = cards.find(item => item.message_id === messageId);
    if (!card || !open) return card || null;
    const snapshot = card.snapshot;
    if (!snapshot || snapshot.proposal_version !== card.proposal_version ||
        snapshot.sha256?.slice(0, 16) !== card.proposal_version) return null;
    if (snapshot.source === 'structured' && (snapshot.document?.schema_version !== 2 ||
        snapshot.document.task_binding?.task_id !== card.task_id ||
        snapshot.document.task_binding?.project_id !== card.project_id)) return null;
    return card;
}
