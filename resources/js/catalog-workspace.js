const MIN_PANEL = 420;
const DIVIDER = 10;

export function createCatalogWorkspace(wire, id, modules = {}) {
    return {
        wire, id, modules, ratio: 0.5, width: 0, dragging: false, pointerId: null, pointerTarget: null,
        states: { left: { dirty: false, busy: false }, right: { dirty: false, busy: false } },
        pending: null, selectorReset: 0, error: '', allowNavigation: false,
        get stacked() { return this.width < MIN_PANEL * 2 + DIVIDER; },
        get minimumPercent() { return this.width > DIVIDER ? Number((MIN_PANEL / (this.width - DIVIDER) * 100).toFixed(2)) : 50; },
        get gridStyle() {
            return { gridTemplateColumns: this.wire.rightModule && !this.stacked ? `${(this.width - DIVIDER) * this.ratio}px ${DIVIDER}px minmax(0, 1fr)` : 'minmax(0, 1fr)' };
        },
        init() {
            this.observer = new ResizeObserver(entries => this.setWidth(entries[0].contentRect.width));
            this.observer.observe(this.$refs.grid);
            this.beforeUnload = event => {
                if (this.allowNavigation || !Object.values(this.states).some(state => state.dirty || state.busy)) return;
                event.preventDefault(); event.returnValue = '';
            };
            this.beforeNavigate = event => {
                if (this.allowNavigation || !event.detail?.url) return;
                if (Object.values(this.states).some(state => state.busy)) {
                    event.preventDefault(); this.showError('Espera a que termine la operación en curso.'); return;
                }
                if (Object.values(this.states).some(state => state.dirty)) {
                    event.preventDefault(); this.pending = { kind: 'navigate', url: String(event.detail.url) };
                    this.$flux.modal(`${this.id}-discard`).show();
                }
            };
            window.addEventListener('beforeunload', this.beforeUnload);
            document.addEventListener('livewire:navigate', this.beforeNavigate);
        },
        destroy() {
            this.endDrag(); this.observer?.disconnect();
            window.removeEventListener('beforeunload', this.beforeUnload);
            document.removeEventListener('livewire:navigate', this.beforeNavigate);
        },
        setWidth(width) { this.width = Math.max(0, Number(width) || 0); if (!this.stacked) this.setRatio(this.ratio); },
        setRatio(value) {
            if (this.stacked) return;
            const minimum = MIN_PANEL / (this.width - DIVIDER);
            this.ratio = Math.min(1 - minimum, Math.max(minimum, Number(value) || 0));
        },
        resetRatio() { this.ratio = 0.5; },
        moveDivider(amount) { this.setRatio(this.ratio + amount); },
        startDrag(event) {
            if (this.stacked || event.button !== 0) return;
            event.preventDefault(); this.dragging = true; this.pointerId = event.pointerId; this.pointerTarget = event.currentTarget;
            this.pointerTarget.setPointerCapture(event.pointerId);
            this.$el.classList.add('is-resizing');
        },
        drag(event) {
            if (!this.dragging || event.pointerId !== this.pointerId || this.stacked) return;
            const bounds = this.$refs.grid.getBoundingClientRect();
            this.setRatio((event.clientX - bounds.left - DIVIDER / 2) / (bounds.width - DIVIDER));
        },
        endDrag() {
            const target = this.pointerTarget, pointer = this.pointerId;
            this.dragging = false; this.pointerTarget = null; this.pointerId = null;
            if (target?.hasPointerCapture?.(pointer)) target.releasePointerCapture(pointer);
            this.$el?.classList.remove('is-resizing');
        },
        moduleOptions(side) {
            const other = side === 'left' ? this.wire.rightModule : this.wire.leftModule;
            return Object.entries(this.wire.availableModules ?? this.modules).filter(([slug]) => slug !== other).map(([value, module]) => ({ value, label: module.label }));
        },
        receiveState(detail) {
            if (detail.workspaceId !== this.id || !['left', 'right'].includes(detail.panelId)) return;
            this.states[detail.panelId] = { dirty: !!detail.dirty, busy: !!detail.busy };
        },
        showError(message) { this.error = message; this.$flux.modal(`${this.id}-error`).show(); },
        requestChange(side, slug) {
            ++this.selectorReset;
            if (!['left', 'right'].includes(side) || !this.moduleOptions(side).some(module => module.value === slug)) return;
            if (this.wire[`${side}Module`] === slug) return;
            return this.request({ kind: 'change', side, slug });
        },
        requestClose() { if (this.wire.rightModule) return this.request({ kind: 'close', side: 'right' }); },
        request(action) {
            if (this.states[action.side].busy) { this.showError('Espera a que termine la operación de este panel.'); return; }
            if (this.states[action.side].dirty) { this.pending = action; this.$flux.modal(`${this.id}-discard`).show(); return; }
            return this.perform(action);
        },
        cancelPending() { this.pending = null; ++this.selectorReset; this.$flux.modal(`${this.id}-discard`).close(); },
        confirmPending() {
            const action = this.pending; this.cancelPending();
            if (!action) return;
            if (action.kind === 'navigate') {
                if (Object.values(this.states).some(state => state.busy)) { this.showError('Espera a que termine la operación en curso.'); return; }
                this.allowNavigation = true; window.Livewire.navigate(action.url); return;
            }
            return this.perform(action);
        },
        async perform(action) {
            if (this.states[action.side].busy) return;
            const wasClosed = !this.wire.rightModule;
            this.states[action.side].busy = true;
            try {
                if (action.kind === 'close') await this.wire.closeRight();
                else await this.wire.changeModule(action.side, action.slug);
                this.states[action.side] = { busy: false, dirty: false };
                if (wasClosed && action.side === 'right') this.resetRatio();
                this.$flux.modal(`${this.id}-choose`).close();
            } catch {
                this.showError('No se pudo cambiar el panel. Revisa tus permisos y vuelve a intentarlo.');
            } finally { this.states[action.side].busy = false; ++this.selectorReset; }
        },
    };
}

export function createWorkspacePanel(wire, workspaceId, panelId) {
    return {
        wire, workspaceId, panelId, baseline: '', busy: false, pending: null, related: new Set(),
        get scope() { return `${this.workspaceId}-${this.panelId}`; },
        get dirty() { return !this.wire.denied && JSON.stringify(this.wire.form) !== this.baseline; },
        init() {
            this.baseline = JSON.stringify(this.wire.form);
            this.$watch(() => JSON.stringify(this.wire.form), () => this.emitState());
            this.emitState();
        },
        emitState() { this.$dispatch('workspace-panel-state', { workspaceId: this.workspaceId, panelId: this.panelId, dirty: this.dirty, busy: this.busy }); },
        requestAction(method, ...args) {
            if (this.busy) return;
            if (this.dirty) { this.pending = { method, args }; this.$flux.modal(`${this.scope}-leave`).show(); return; }
            return this.run(method, args, true);
        },
        confirmAction() {
            const action = this.pending; this.pending = null; this.$flux.modal(`${this.scope}-leave`).close();
            if (action) return this.run(action.method, action.args, true);
        },
        async run(method, args = [], reset = false) {
            if (this.busy) return false;
            this.busy = true; this.emitState();
            try {
                const result = await this.wire[method](...args);
                await this.$nextTick();
                if ((reset && result !== false) || this.wire.denied) this.baseline = JSON.stringify(this.wire.form);
                return result;
            } finally {
                this.busy = false; this.emitState();
                const queued = [...this.related]; this.related.clear();
                for (const catalog of queued) await this.run('refreshRelated', [catalog]);
            }
        },
        relatedChange(detail) {
            if (detail.workspaceId !== this.workspaceId || detail.panelId === this.panelId || this.wire.denied) return;
            if (this.busy) { this.related.add(detail.catalog); return; }
            return this.run('refreshRelated', [detail.catalog]);
        },
        showNotice(detail) {
            if (detail.workspaceId === this.workspaceId && detail.panelId === this.panelId) this.$flux.modal(`${this.scope}-notice`).show();
        },
    };
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('catalogWorkspace', createCatalogWorkspace);
    window.Alpine.data('workspacePanel', createWorkspacePanel);
});
