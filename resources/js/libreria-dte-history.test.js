import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createDteHistoryState } from './libreria-dte-history.js';

test('JSON downloads on demand with its filename and denied requests do not create files', async t => {
    const state = createDteHistoryState();
    const shown = [];
    state.$flux = { modal: name => ({ show: () => shown.push(name) }) };
    const calls = [];
    const links = [];
    const blob = new Blob(['{"descripcion":"Prueba"}'], { type: 'application/json' });
    t.mock.method(globalThis.URL, 'createObjectURL', value => { assert.equal(value, blob); return 'blob:test-dte'; });
    t.mock.method(globalThis.URL, 'revokeObjectURL', url => assert.equal(url, 'blob:test-dte'));
    t.mock.method(globalThis, 'setTimeout', callback => callback());
    const previousDocument = globalThis.document;
    t.after(() => {
        if (previousDocument === undefined) delete globalThis.document;
        else globalThis.document = previousDocument;
    });
    globalThis.document = { createElement: () => {
        const link = { click() { this.clicked = true; }, remove() {} };
        links.push(link);
        return link;
    }, body: { appendChild() {} } };
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        calls.push({ url, options });
        return { ok: true, blob: async () => blob, headers: new Headers({ 'Content-Disposition': 'attachment; filename="DTE-01.json"' }) };
    });
    assert.equal(calls.length, 0);
    await state.downloadJson('/dte/1/json');
    assert.equal(links[0].download, 'DTE-01.json');
    assert.equal(links[0].href, 'blob:test-dte');
    assert.equal(links[0].clicked, true);
    assert.equal(calls[0].options.credentials, 'same-origin');
    assert.deepEqual(shown, []);
    t.mock.method(globalThis, 'fetch', async () => ({ ok: false }));
    await state.downloadJson('/dte/2/json');
    assert.equal(links.length, 1);
    assert.equal(state.jsonLoading, false);
    assert.match(state.generationNotice, /permisos/);
});

test('history confirms and submits the existing invalidation flow once then refreshes the list', async () => {
    const state = createDteHistoryState();
    let refreshed = 0;
    let resolve;
    const posts = [];
    state.$flux = { modal: () => ({ show() {} }) };
    state.$wire = { refresh: async () => { refreshed++; } };
    state.invalidation.storeUrl = '/invalidation/7';
    state.invalidationForm.confirmed = true;
    state.postGeneration = (url, body) => {
        posts.push({ url, body });
        return new Promise(done => { resolve = done; });
    };
    const pending = state.prepareInvalidation();
    await state.prepareInvalidation();
    resolve({ id: 7, applied: true, invalidationState: 'ACEPTADO', message: 'Anulada' });
    await pending;
    assert.equal(posts.length, 1);
    assert.equal(posts[0].body.confirmed, true);
    assert.equal(state.invalidation.event.applied, true);
    assert.equal(state.invalidating, false);
    assert.equal(refreshed, 1);
});
