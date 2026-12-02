export function createRegistrationState() {
    return {
        registrationRequest: null, pendingRegistration: null, registrationRequests: [],
        registrationSearch: '', registrationPage: 1, registrationPages: 1,
        registrationLoading: false, registrationError: '', registrationSequence: 0,

        resetRegistration() {
            ++this.registrationSequence;
            this.registrationRequest = null;
            this.pendingRegistration = null;
            this.registrationLoading = false;
        },

        async openRegistrationRequests() {
            this.requestSource = 'Registro';
            this.$flux.modal('sale-requests').show();
            await this.searchRegistrationRequests();
        },

        async registrationGet(url) {
            const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
            const data = await response.json();
            if (!response.ok) throw new Error(Object.values(data.errors || {}).flat().join(' ') || data.message || 'No se pudo consultar la solicitud.');
            return data;
        },

        async searchRegistrationRequests(page = 1) {
            if (!this.saleCatalogs.registrationRequestsUrl) return;
            const sequence = ++this.registrationSequence;
            this.registrationLoading = true; this.registrationError = ''; this.registrationRequests = [];
            try {
                const query = new URLSearchParams({ q: this.registrationSearch.trim(), page });
                const data = await this.registrationGet(`${this.saleCatalogs.registrationRequestsUrl}?${query}`);
                if (sequence !== this.registrationSequence) return;
                this.registrationRequests = data.data; this.registrationPage = data.page; this.registrationPages = data.pages;
            } catch (error) {
                if (sequence === this.registrationSequence) this.registrationError = error.message;
            } finally { if (sequence === this.registrationSequence) this.registrationLoading = false; }
        },

        async selectRegistrationRequest(id) {
            if (this.generating || this.quoteLoading || !this.saleCatalogs.registrationRequestsUrl) return;
            const sequence = ++this.registrationSequence;
            this.registrationLoading = true; this.registrationError = '';
            try {
                const data = await this.registrationGet(`${this.saleCatalogs.registrationRequestsUrl}/${id}`);
                if (sequence !== this.registrationSequence) return;
                if (this.items.length || this.generated) {
                    this.pendingRegistration = data;
                    this.$flux.modal('sale-registration-replace').show();
                } else this.applyRegistrationRequest(data);
            } catch (error) { if (sequence === this.registrationSequence) this.registrationError = error.message; }
            finally { if (sequence === this.registrationSequence) this.registrationLoading = false; }
        },

        confirmRegistrationReplacement() {
            if (this.generating || this.quoteLoading || !this.pendingRegistration) return;
            this.applyRegistrationRequest(this.pendingRegistration);
        },

        applyRegistrationRequest(data) {
            if (this.generating || this.quoteLoading || !data.items?.length) return;
            this.newSale();
            this.registrationRequest = { id: data.id, version: data.version, student: data.student, requester: data.requester, observation: data.observation || '' };
            this.client.student = data.student.code || data.student.name;
            this.items = data.items.map(line => ({ id: `registration-${data.id}-${line.lineId}`, productId: line.productId,
                code: line.code, name: line.name, quantity: line.quantity, requestedQuantity: line.quantity,
                registrationRequestLineId: line.lineId, registrationObservation: line.observation,
                netPrice: line.netPrice, price: Number(line.netPrice) * (line.tax === 'A' ? 113 : 100),
                taxable: line.tax === 'A', productType: line.productType, priceType: line.priceType,
                unit: line.unit, stock: line.stock, discountAllowed: line.allowsDiscount, discount: 0,
            }));
            this.$flux.modal('sale-registration-replace').close();
            this.$flux.modal('sale-requests').close();
        },
    };
}
