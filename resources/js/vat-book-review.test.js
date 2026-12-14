import assert from 'node:assert/strict';
import { test } from 'node:test';

globalThis.document = { addEventListener() {} };
globalThis.window = { location: { origin: 'https://example.test' } };
globalThis.FormData = class {
    constructor(form) { this.fields = form.fields; }
    [Symbol.iterator]() { return new URLSearchParams(this.fields)[Symbol.iterator](); }
};
const { createVatBookReview } = await import('./vat-book-review.js');
const filters = { from: '2026-12-01', to: '2026-12-14', document_type: '03', format: 'pdf' };
const issue = { key: 'A', id: 1, number: 'DTE-03-P001', uuid: 'A', client: 'José Pérez', messages: ['Sello de recepción: sin dato.'] };
const json = (body, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });

function setup(responses) {
    const calls = [];
    const shown = [];
    const saved = [];
    globalThis.fetch = async (url, options) => {
        calls.push({ url, options });
        const response = responses.shift();
        if (response instanceof Error) throw response;
        assert.ok(response, 'No se esperaba otra petición.');
        return response;
    };
    const state = createVatBookReview({ reviewUrl: '/review', downloadUrl: '/download', diagnosticUrl: '/diagnostic', documentUrl: '/document/__id__' });
    state.$flux = { modal: name => ({ show: () => shown.push(name), close() {} }) };
    state.save = (blob, filename) => saved.push({ blob, filename });
    return { state, calls, shown, saved };
}

test('generating a blocked VAT book opens the review without downloading or hiding the causes', async () => {
    const { state, calls, shown, saved } = setup([json({ ready: false, issues: [issue], filters })]);
    await state.generate({ fields: filters });
    assert.equal(calls.length, 1);
    assert.equal(saved.length, 0);
    assert.deepEqual(shown, ['vat-book-review']);
    assert.equal(state.busy, false);
    state.search = 'jose';
    assert.equal(state.visibleIssues.length, 1);
    state.search = 'sello';
    assert.equal(state.visibleIssues.length, 1);
    assert.equal(new URL(state.diagnosticUrl).searchParams.get('from'), filters.from);
});

test('an approved VAT review downloads the selected format and uses JSON validation errors', async () => {
    const { state, calls, saved } = setup([json({ ready: true, issues: [], filters }), new Response('%PDF-test', { headers: { 'content-type': 'application/pdf' } })]);
    await state.generate({ fields: filters });
    assert.equal(saved.length, 1);
    assert.equal(saved[0].filename, 'libro-iva-03-2026-12-01-2026-12-14.pdf');
    assert.equal(calls[1].options.headers.Accept, 'application/json');
    assert.equal(state.busy, false);
    assert.match(state.notice, /descargado correctamente/);
});

test('a change between review and export reopens the live diagnosis and never saves an invalid report', async () => {
    const { state, shown, saved } = setup([
        json({ ready: true, issues: [], filters }),
        json({ errors: { vat_book_review: ['Cambió la confirmación del DTE.'] } }, 422),
        json({ ready: false, issues: [issue], filters }),
    ]);
    await state.generate({ fields: filters });
    assert.equal(saved.length, 0);
    assert.deepEqual(shown, ['vat-book-review']);
    assert.equal(state.reviewData.ready, false);
    assert.equal(state.error, 'Cambió la confirmación del DTE.');
    assert.equal(state.busy, false);
});

test('separate summaries are downloaded as one ZIP without using the selected document extension', async () => {
    const { state, saved } = setup([json({ ready: true, issues: [], filters }), new Response('ZIP-test', { headers: { 'content-type': 'application/zip' } })]);
    await state.generate({ fields: { ...filters, document_type: '01', include_dte_range: '1' } });
    assert.equal(saved.length, 1);
    assert.equal(saved[0].filename, 'libro-iva-01-2026-12-01-2026-12-14.zip');
    assert.match(state.notice, /archivos separados/);
});

test('rechecking recovers from connection errors in Spanish without generating a document', async () => {
    const { state, saved, calls } = setup([new TypeError('Failed to fetch'), json({ ready: true, issues: [], filters })]);
    await state.review({ fields: filters });
    assert.match(state.error, /Comprueba la conexión/);
    assert.equal(state.busy, false);
    await state.review();
    assert.equal(state.reviewData.ready, true);
    assert.equal(saved.length, 0);
    assert.equal(calls.length, 2);
    state.busy = true;
    await state.review();
    assert.equal(calls.length, 2);
});

test('DTE detail uses the authorized read only endpoint and returns to the same review', async () => {
    const { state, calls, shown } = setup([json({ document: { identificacion: { tipoDte: '03' } }, client: 'José Pérez' })]);
    state.filters = new URLSearchParams(filters).toString();
    await state.openDocument(issue);
    assert.equal(new URL(calls[0].url).pathname, '/document/1');
    assert.equal(state.documentBusy, false);
    assert.match(state.documentText, /tipoDte/);
    state.backToReview();
    assert.deepEqual(shown, ['vat-book-document', 'vat-book-review']);
});
