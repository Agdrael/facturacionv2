import assert from 'node:assert/strict';
import { test } from 'node:test';

globalThis.document = { addEventListener() {}, removeEventListener() {} };
globalThis.window = { addEventListener() {}, removeEventListener() {} };
const { createCatalogWorkspace, createWorkspacePanel } = await import('./catalog-workspace.js');

function workspace() {
    const calls = [], modals = [];
    const wire = { leftModule: 'productos', rightModule: null,
        async changeModule(side, slug) { calls.push([side, slug]); this[side + 'Module'] = slug; },
        async closeRight() { calls.push(['close']); this.rightModule = null; },
    };
    const state = createCatalogWorkspace(wire, 'ws', { productos: { label: 'Productos' }, cuentas: { label: 'Cuentas' }, clientes: { label: 'Clientes' } });
    state.$flux = { modal: name => ({ show: () => modals.push(name), close() {} }) };
    state.$el = { classList: { add() {}, remove() {} } };
    state.$refs = { grid: { getBoundingClientRect: () => ({ left: 0, width: state.width }) } };
    return { state, wire, calls, modals };
}

test('splitter starts at half, clamps each panel at 420px and stacks below 850px', () => {
    const { state, wire, calls } = workspace();
    state.setWidth(1200); wire.rightModule = 'cuentas';
    assert.equal(state.ratio, 0.5);
    state.setRatio(0); assert.equal((state.width - 10) * state.ratio, 420);
    state.setRatio(1); assert.ok(Math.abs((state.width - 10) * (1 - state.ratio) - 420) < 0.00001);
    state.setWidth(850); assert.equal(state.stacked, false); assert.equal(state.ratio, 0.5);
    state.setWidth(849); assert.equal(state.stacked, true); assert.equal(state.gridStyle.gridTemplateColumns, 'minmax(0, 1fr)');
    assert.equal(wire.rightModule, 'cuentas'); assert.deepEqual(calls, []);
});

test('pointer capture, keyboard resizing and reset never call Livewire', () => {
    const { state, calls } = workspace(); state.setWidth(1210);
    let captured = false;
    const target = { setPointerCapture() { captured = true; }, hasPointerCapture() { return captured; }, releasePointerCapture() { captured = false; } };
    state.startDrag({ button: 0, pointerId: 4, currentTarget: target, preventDefault() {} });
    assert.equal(captured, true);
    state.drag({ pointerId: 4, clientX: 725 }); assert.ok(Math.abs(state.ratio - 0.6) < 0.001);
    state.moveDivider(-0.02); assert.ok(state.ratio < 0.6);
    state.endDrag(); assert.equal(captured, false); assert.equal(state.dragging, false);
    state.resetRatio(); assert.equal(state.ratio, 0.5); assert.deepEqual(calls, []);
});

test('opening or closing right preserves left state and opening resets to half', async () => {
    const { state, wire, calls } = workspace(); state.setWidth(1400); state.ratio = 0.6;
    state.receiveState({ workspaceId: 'ws', panelId: 'left', dirty: true, busy: false });
    await state.requestChange('right', 'cuentas'); assert.equal(state.ratio, 0.5); assert.equal(state.states.left.dirty, true);
    await state.requestClose(); assert.equal(wire.leftModule, 'productos'); assert.equal(state.states.left.dirty, true);
    assert.deepEqual(calls, [['right', 'cuentas'], ['close']]);
    await state.requestChange('right', 'productos'); assert.equal(calls.length, 2);
});

test('dirty changes can be cancelled and busy panels cannot close or change', async () => {
    const { state, wire, calls, modals } = workspace(); wire.rightModule = 'cuentas';
    state.receiveState({ workspaceId: 'another', panelId: 'right', dirty: true }); assert.equal(state.states.right.dirty, false);
    state.receiveState({ workspaceId: 'ws', panelId: 'right', dirty: true });
    state.requestClose(); assert.equal(state.pending.kind, 'close'); assert.ok(modals.includes('ws-discard')); assert.deepEqual(calls, []);
    state.cancelPending(); assert.equal(wire.rightModule, 'cuentas'); assert.equal(state.states.right.dirty, true);
    state.states.right.busy = true; await state.requestChange('right', 'clientes'); assert.deepEqual(calls, []);
    state.states.right.busy = false; state.requestClose(); await state.confirmPending(); assert.equal(wire.rightModule, null);
});

test('navigation and unload warn about drafts and defer navigation until confirmed', () => {
    const { state } = workspace(); let prevented = false, destination = null;
    globalThis.ResizeObserver = class { observe() {} disconnect() {} };
    window.Livewire = { navigate(url) { destination = url; } }; state.init();
    state.states.left.dirty = true;
    state.beforeNavigate({ detail: { url: '/contaduria/productos' }, preventDefault() { prevented = true; } });
    assert.equal(prevented, true); assert.equal(destination, null);
    state.cancelPending(); assert.equal(destination, null);
    state.beforeNavigate({ detail: { url: '/dashboard' }, preventDefault() {} }); state.confirmPending(); assert.equal(destination, '/dashboard');
    state.allowNavigation = false; const event = { preventDefault() { this.prevented = true; } }; state.beforeUnload(event); assert.equal(event.prevented, true); state.destroy();
});

function panel(wire) {
    const state = createWorkspacePanel(wire, 'ws', 'left');
    state.events = []; state.$dispatch = (name, detail) => state.events.push({ name, detail });
    state.$nextTick = async () => {}; state.$watch = () => {};
    state.$flux = { modal: () => ({ show() {}, close() {} }) }; state.init(); return state;
}

test('failed validation retains the dirty draft and a successful save resets it', async () => {
    const wire = { form: { name: '' }, denied: false, async save() { return false; } };
    const state = panel(wire); wire.form.name = 'Nuevo'; assert.equal(state.dirty, true);
    await state.run('save', [], true); assert.equal(state.dirty, true);
    wire.save = async () => { wire.form = {}; return true; };
    await state.run('save', [], true); assert.equal(state.dirty, false); assert.equal(state.busy, false);
});

test('related updates queue while saving, filter scope and preserve form data', async () => {
    let finish; const refreshes = [];
    const wire = { form: { name: 'Mi borrador' }, denied: false, save: () => new Promise(resolve => { finish = resolve; }), async refreshRelated(catalog) { refreshes.push(catalog); } };
    const state = panel(wire); const saving = state.run('save'); assert.equal(state.busy, true);
    state.relatedChange({ workspaceId: 'other', panelId: 'right', catalog: 'productos' });
    state.relatedChange({ workspaceId: 'ws', panelId: 'left', catalog: 'productos' });
    state.relatedChange({ workspaceId: 'ws', panelId: 'right', catalog: 'cuentas' });
    state.relatedChange({ workspaceId: 'ws', panelId: 'right', catalog: 'cuentas' });
    assert.deepEqual(refreshes, []); finish(false); await saving;
    assert.deepEqual(refreshes, ['cuentas']); assert.equal(wire.form.name, 'Mi borrador'); assert.equal(state.busy, false);
});
