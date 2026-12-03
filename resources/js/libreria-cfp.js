export function createCfpState() {
    return {
        cfpRequest: null, pendingCfp: null, cfpRequests: [],
        cfpSearch: '', cfpPage: 1, cfpPages: 1,
        cfpLoading: false, cfpError: '', cfpSequence: 0,

        resetCfp() {
            ++this.cfpSequence;
            this.cfpRequest = null;
            this.pendingCfp = null;
            this.cfpLoading = false;
        },

        async openCfpRequests() {
            this.requestSource = 'CFP';
            this.$flux.modal('sale-requests').show();
            await this.searchCfpRequests();
        },

        async cfpGet(url) {
            const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
            const data = await response.json();
            if (!response.ok) throw new Error(Object.values(data.errors || {}).flat().join(' ') || data.message || 'No se pudo consultar la solicitud.');
            return data;
        },

        async searchCfpRequests(page = 1) {
            if (!this.saleCatalogs.cfpRequestsUrl) return;
            const sequence = ++this.cfpSequence;
            this.cfpLoading = true; this.cfpError = ''; this.cfpRequests = [];
            try {
                const query = new URLSearchParams({ q: this.cfpSearch.trim(), page });
                const data = await this.cfpGet(`${this.saleCatalogs.cfpRequestsUrl}?${query}`);
                if (sequence !== this.cfpSequence) return;
                this.cfpRequests = data.data; this.cfpPage = data.page; this.cfpPages = data.pages;
            } catch (error) {
                if (sequence === this.cfpSequence) this.cfpError = error.message;
            } finally { if (sequence === this.cfpSequence) this.cfpLoading = false; }
        },

        async selectCfpRequest(id) {
            if (this.generating || this.quoteLoading || !this.saleCatalogs.cfpRequestsUrl) return;
            const sequence = ++this.cfpSequence;
            this.cfpLoading = true; this.cfpError = '';
            try {
                const data = await this.cfpGet(`${this.saleCatalogs.cfpRequestsUrl}/${id}`);
                if (sequence !== this.cfpSequence) return;
                if (this.items.length || this.generated) {
                    this.pendingCfp = data;
                    this.$flux.modal('sale-cfp-replace').show();
                } else this.applyCfpRequest(data);
            } catch (error) { if (sequence === this.cfpSequence) this.cfpError = error.message; }
            finally { if (sequence === this.cfpSequence) this.cfpLoading = false; }
        },

        confirmCfpReplacement() {
            if (this.generating || this.quoteLoading || !this.pendingCfp) return;
            this.applyCfpRequest(this.pendingCfp);
        },

        applyCfpRequest(data) {
            if (this.generating || this.quoteLoading || !data.items?.length) return;
            this.newSale();
            this.cfpRequest = { id: data.id, version: data.version, person: data.person, requester: data.requester, observation: data.observation || '' };
            const { source, ...person } = data.person;
            this.client = { ...this.client, ...Object.fromEntries(Object.entries(person).map(([key, value]) => [key, value ?? ''])), id: person.id ?? null, documents: { [person.documentType || '13']: person.document || '' } };
            this.clientIsDefault = false;
            this.observation = data.observation || '';
            this.document.discount = Number(data.discount || 0);
            this.items = data.items.map(line => ({ id: `cfp-${data.id}-${line.lineId}`, productId: line.productId,
                code: line.code, name: line.name, quantity: line.quantity, requestedQuantity: line.quantity,
                cfpRequestLineId: line.lineId, cfpObservation: line.observation,
                netPrice: line.netPrice, price: Number(line.netPrice) * (line.tax === 'A' ? 113 : 100),
                taxable: line.tax === 'A', productType: line.productType, priceType: line.priceType,
                unit: line.unit, stock: line.stock, discountAllowed: line.allowsDiscount, discount: 0,
            }));
            this.$flux.modal('sale-cfp-replace').close();
            this.$flux.modal('sale-requests').close();
        },
    };
}
