import assert from 'node:assert/strict';
import test from 'node:test';
import {readProposalAlert} from '../../resources/assets/js/pages/manage/components/proposalAlerts.mjs';

function fixture() {
    const calls = [];
    return {
        state: {userId: 9}, calls,
        async dispatch(action, {url, data}) {
            assert.equal(action, 'call');
            assert.equal(url, 'project/gates/alerts');
            calls.push(data);
            const ids = data.message_ids.split(',').map(Number);
            return {data: ids.reverse().map(message_id => ({message_id}))};
        },
    };
}

test('batch at most 20 messages, match by ID and never cache a previous response', async () => {
    const store = fixture();
    const ids = [1, 1, ...Array.from({length: 21}, (_, i) => i + 2)];
    const values = await Promise.all(ids.map(id => readProposalAlert(store, id)));
    assert.deepEqual(values.map(value => value.message_id), ids);
    assert.equal(store.calls.length, 2);
    assert.equal(store.calls[0].message_ids.split(',').length, 20);
    assert.equal(store.calls[1].message_ids, '21,22');
    await readProposalAlert(store, 1);
    assert.equal(store.calls.length, 3);
});

test('opening a message checks the session, document binding and version in a separate read', async () => {
    const store = fixture();
    const card = {
        message_id: 2, task_id: 7, project_id: 8, proposal_version: 'a'.repeat(16),
        snapshot: {
            source: 'structured', sha256: 'a'.repeat(64), proposal_version: 'a'.repeat(16),
            document: {schema_version: 2, task_binding: {task_id: 7, project_id: 8}},
        },
    };
    store.dispatch = async (_, {data}) => {
        store.calls.push(data);
        return {data: [card]};
    };
    const load = () => readProposalAlert(store, 2, true);
    assert.deepEqual(await Promise.all([readProposalAlert(store, 1), load()]), [null, card]);
    assert.deepEqual(store.calls[1], {message_ids: '2', open: '1'});
    card.snapshot.document.task_binding.task_id = 9;
    assert.equal(await load(), null);
    card.snapshot.document.task_binding.task_id = 7;
    card.snapshot.sha256 = 'b'.repeat(64);
    assert.equal(await load(), null);
    const pending = readProposalAlert(store, 2);
    await Promise.resolve();
    store.state.userId = 10;
    assert.equal(await pending, null);
});

test('retry after a failed batch and ignore missing message IDs', async () => {
    const store = fixture();
    const original = store.dispatch;
    store.dispatch = async () => { throw new Error('offline'); };
    await assert.rejects(readProposalAlert(store, 1), /offline/);
    store.dispatch = original;
    assert.equal(await readProposalAlert(store, undefined), null);
    assert.equal(await readProposalAlert(store, '1,2'), null);
    assert.deepEqual(await readProposalAlert(store, '2'), {message_id: 2});
    assert.equal(store.calls.length, 1);
});
