export function applyRequisitionWorkspace(workspace) {
    const original = Object.fromEntries(['addProduct', 'stockLimit', 'newSale', 'init', 'generationBase', 'openPayment', 'openHistoryDetail'].filter(key => typeof workspace[key] === 'function').map(key => [key, workspace[key]]));
    Object.assign(workspace, {
        internalEditorId: null,
        internalDraft: {},
        internalValues: { department: '', requester: '', authorizer: '' },
        internalError: '',
        requisitionDetail: null,
        requisitionDetailLoading: false,
        requisitionDetailSequence: 0,

        init() {
            original.init.call(this);
            this.requisitionDefaults();
        },

        requisitionDefaults() {
            this.document.type = '01';
            this.document.discount = 20;
            this.document.account = '11010101';
            this.document.date = new Intl.DateTimeFormat('en-CA', { timeZone: 'America/El_Salvador', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
            this.operation = '1';
        },

        addProduct(product, quantity = null) {
            const lineKey = globalThis.crypto.randomUUID();
            original.addProduct.call(this, { ...product, id: lineKey, lineKey, internal: {} }, quantity);
        },

        stockLimit(product) {
            const limit = original.stockLimit.call(this, product);
            const others = this.items.reduce((sum, row) => row.id !== product.id && String(row.productId) === String(product.productId) ? sum + Math.round(Number(row.quantity) * 100) : sum, 0);
            return Number.isFinite(limit) ? Math.max(0, Math.round(limit * 100) - others) / 100 : limit;
        },

        internalComplete(item) {
            return Boolean(item.internal?.department?.id && item.internal?.requester?.id && item.internal?.authorizer?.id);
        },

        internalSummary(item) {
            if (!this.internalComplete(item)) return 'Completa departamento, solicitante y autorizador';
            return item.internal.department.name + ' · Solicita: ' + item.internal.requester.name + ' · Autoriza: ' + item.internal.authorizer.name;
        },

        editInternal(item) {
            this.internalEditorId = item.id;
            this.internalDraft = JSON.parse(JSON.stringify(item.internal || {}));
            this.internalValues = Object.fromEntries(['department', 'requester', 'authorizer'].map(kind => [kind, String(this.internalDraft[kind]?.id ?? '')]));
            this.internalError = '';
            this.$flux.modal('requisition-internal').show();
        },

        internalProduct() {
            return this.items.find(item => item.id === this.internalEditorId) || null;
        },

        chooseInternal(kind, option) {
            if (!option) return;
            this.internalDraft[kind] = { ...option };
            this.internalValues[kind] = String(option.id);
            this.internalError = '';
        },

        saveInternal() {
            if (!this.internalDraft.department?.id || !this.internalDraft.requester?.id || !this.internalDraft.authorizer?.id) {
                this.internalError = 'Selecciona departamento, solicitante y autorizador.';
                return;
            }
            const item = this.items.find(row => row.id === this.internalEditorId);
            if (item) item.internal = JSON.parse(JSON.stringify(this.internalDraft));
            this.$flux.modal('requisition-internal').close();
        },

        generationBase() {
            const data = original.generationBase.call(this);
            return {
                ...data, document: { ...data.document, type: '01', discount: 20 }, operation: '1', observation: null, internalObservation: this.observation,
                items: data.items.map((line, index) => ({ ...line, discount: 0, lineKey: this.items[index].lineKey,
                    departmentId: this.items[index].internal?.department?.id || null,
                    requesterId: String(this.items[index].internal?.requester?.id || ''),
                    authorizerId: String(this.items[index].internal?.authorizer?.id || ''),
                    internalObservation: this.items[index].internal?.observation || null })),
            };
        },

        async openPayment() {
            const missing = this.items.filter(item => !this.internalComplete(item));
            if (missing.length) {
                this.showGenerationNotice('Completa los datos internos de ' + missing.length + ' producto(s) antes de continuar.');
                return;
            }
            return original.openPayment.call(this);
        },

        async openHistoryDetail(sale) {
            this.requisitionDetail = null;
            this.requisitionDetailLoading = true;
            const sequence = ++this.requisitionDetailSequence;
            original.openHistoryDetail.call(this, sale);
            try {
                const response = await fetch(sale.detailUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error();
                const detail = await response.json();
                if (sequence === this.requisitionDetailSequence) this.requisitionDetail = detail;
            } catch {
                if (sequence === this.requisitionDetailSequence) this.showGenerationNotice('No se pudo cargar el detalle interno. Intenta nuevamente.');
            } finally {
                if (sequence === this.requisitionDetailSequence) this.requisitionDetailLoading = false;
            }
        },

        editClient() {},
        newSale() {
            original.newSale.call(this);
            this.requisitionDefaults();
            this.internalEditorId = null;
            this.internalDraft = {};
        },
    });
    return workspace;
}
