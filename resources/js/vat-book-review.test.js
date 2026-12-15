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
    const { state, calls, shown, saved } = setup([
        json({ errors: { vat_book_review: ['Hay documentos por revisar.'] } }, 422),
        json({ ready: false, issues: [issue], filters }),
    ]);
    await state.generate({ fields: filters });
    assert.equal(calls.length, 2);
    assert.equal(new URL(calls[0].url).pathname, '/download');
    assert.equal(new URL(calls[1].url).pathname, '/review');
    assert.equal(saved.length, 0);
    assert.deepEqual(shown, ['vat-book-review']);
    assert.equal(state.busy, false);
    state.search = 'jose';
    assert.equal(state.visibleIssues.length, 1);
    state.search = 'sello';
    assert.equal(state.visibleIssues.length, 1);
    assert.equal(new URL(state.diagnosticUrl).searchParams.get('from'), filters.from);
});

test('generating a valid VAT book downloads directly without a duplicate review request', async () => {
    const { state, calls, saved } = setup([new Response('%PDF-test', { headers: { 'content-type': 'application/pdf' } })]);
    await state.generate({ fields: filters });
    assert.equal(saved.length, 1);
    assert.equal(saved[0].filename, 'libro-iva-03-2026-12-01-2026-12-14.pdf');
    assert.equal(calls.length, 1);
    assert.equal(new URL(calls[0].url).pathname, '/download');
    assert.equal(calls[0].options.headers.Accept, 'application/json');
    assert.equal(state.busy, false);
    assert.match(state.notice, /descargado correctamente/);
});

test('a change between review and export reopens the live diagnosis and never saves an invalid report', async () => {
    const { state, shown, saved } = setup([
        json({ errors: { vat_book_review: ['Cambió la confirmación del DTE.'] } }, 422),
        json({ ready: false, issues: [issue], filters }),
    ]);
    state.filters = new URLSearchParams(filters).toString();
    state.reviewData = { ready: true, issues: [], filters };
    await state.generateReviewed();
    assert.equal(saved.length, 0);
    assert.deepEqual(shown, ['vat-book-review']);
    assert.equal(state.reviewData.ready, false);
    assert.equal(state.error, 'Cambió la confirmación del DTE.');
    assert.equal(state.busy, false);
});

test('separate summaries are downloaded as one ZIP without using the selected document extension', async () => {
    const { state, saved } = setup([new Response(new Uint8Array([80, 75, 3, 4, 1, 2, 3]), { headers: { 'content-type': 'application/zip' } })]);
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

test('ZIP downloads accept alternate or missing MIME headers using the file signature', async () => {
    for (const mime of ['application/x-zip-compressed', 'application/octet-stream', null]) {
        const headers = mime ? { 'content-type': mime } : {};
        const { state, saved } = setup([new Response(new Uint8Array([80, 75, 3, 4, 1]), { headers })]);
        await state.generate({ fields: { ...filters, document_type: '01', include_daily_summary: '1' } });
        assert.equal(saved.length, 1);
        assert.match(saved[0].filename, /\.zip$/);
        assert.equal(state.error, '');
    }
});

test('an Excel binary response remains XLSX and is not confused with a ZIP of summaries', async () => {
    const { state, saved } = setup([new Response(new Uint8Array([80, 75, 3, 4, 1]), { headers: { 'content-type': 'application/octet-stream' } })]);
    await state.generate({ fields: { ...filters, format: 'xlsx' } });
    assert.equal(saved.length, 1);
    assert.match(saved[0].filename, /\.xlsx$/);
});

test('a successful HTML response is diagnosed rather than downloaded as a report', async () => {
    const { state, saved } = setup([new Response('<!DOCTYPE html><html>Inicio</html>', { headers: { 'content-type': 'text/html' } })]);
    await state.generate({ fields: filters });
    assert.equal(saved.length, 0);
    assert.match(state.error, /descarga/);
    assert.match(state.error, /HTTP 200/);
    assert.match(state.error, /text\/html/);
    assert.equal(state.busy, false);
});

test('gateway timeouts report the HTTP status even when Laravel provides no JSON error', async () => {
    const { state, saved } = setup([new Response('<html>Gateway Timeout</html>', { status: 504, headers: { 'content-type': 'text/html' } })]);
    await state.generate({ fields: filters });
    assert.equal(saved.length, 0);
    assert.match(state.error, /HTTP 504/);
    assert.match(state.error, /tiempo de espera/);
    assert.equal(state.busy, false);
});

test('review failures identify the failing stage and server status', async () => {
    const { state, saved, calls } = setup([new Response('<html>Error</html>', { status: 502, headers: { 'content-type': 'text/html' } })]);
    await state.review({ fields: filters });
    assert.equal(saved.length, 0);
    assert.equal(calls.length, 1);
    assert.match(state.error, /revisión/);
    assert.match(state.error, /HTTP 502/);
});

test('background generation polls small status responses and downloads the completed ZIP', async () => {
    const queued = { id: 'job', status: 'queued', statusUrl: '/status/job', message: 'En cola.' };
    const { state, calls, saved } = setup([
        json(queued, 202), json({ ...queued, status: 'processing' }),
        json({ ...queued, status: 'ready', downloadUrl: '/file/job' }),
        new Response(new Uint8Array([80, 75, 3, 4, 1]), { headers: { 'content-type': 'application/zip' } }),
    ]);
    state.config.startUrl = '/prepare';
    state.config.csrfToken = 'csrf-token';
    state.pause = async () => {};
    await state.generate({ fields: { ...filters, document_type: '01', include_daily_summary: '1', include_dte_range: '1' } });
    assert.equal(calls.length, 4);
    assert.equal(calls[0].options.method, 'POST');
    assert.equal(calls[0].options.headers['X-CSRF-TOKEN'], 'csrf-token');
    assert.equal(calls[3].url, '/file/job');
    assert.equal(saved.length, 1);
    assert.match(saved[0].filename, /\.zip$/);
    assert.equal(state.exportJob, null);
    assert.equal(state.busy, false);
});

test('a polling connection failure resumes the same background job without submitting another export', async () => {
    const queued = { id: 'job', status: 'queued', statusUrl: '/status/job' };
    const { state, calls, saved } = setup([
        json(queued, 202), new TypeError('Failed to fetch'),
        json({ ...queued, status: 'ready', downloadUrl: '/file/job' }), new Response('%PDF-test'),
    ]);
    state.config.startUrl = '/prepare';
    state.pause = async () => {};
    await state.generate({ fields: filters });
    assert.equal(state.exportJob.id, 'job');
    assert.equal(saved.length, 0);
    await state.generate({ fields: filters });
    assert.equal(calls.filter(call => call.options.method === 'POST').length, 1);
    assert.equal(saved.length, 1);
    assert.equal(state.error, '');
});

test('background fiscal problems open the cached diagnosis without another expensive review request', async () => {
    const queued = { id: 'job', status: 'queued', statusUrl: '/status/job' };
    const { state, calls, shown, saved } = setup([
        json(queued, 202), json({ ...queued, status: 'failed', message: 'Revisa el sello.', review: { ready: false, issues: [issue] } }),
    ]);
    state.config.startUrl = '/prepare';
    state.pause = async () => {};
    await state.generate({ fields: filters });
    assert.equal(calls.length, 2);
    assert.deepEqual(shown, ['vat-book-review']);
    assert.equal(state.reviewData.ready, false);
    assert.equal(state.exportJob, null);
    assert.equal(state.error, 'Revisa el sello.');
    assert.equal(saved.length, 0);
});
