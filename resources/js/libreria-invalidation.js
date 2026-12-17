export function createInvalidationState() {
    return {
        invalidationLoading: false, invalidating: false,
        invalidation: { number: '', reasonTypes: [], identityDocuments: [], event: null, storeUrl: null },
        invalidationForm: { reasonType: '2', reason: '', replacement: null, responsibleName: '', responsibleType: '13', responsibleDocument: '', requesterName: '', requesterType: '13', requesterDocument: '', confirmed: false },

        async postGeneration(url, body = {}) {
            let response;
            try { response = await fetch(url, {
                method: 'POST', credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector?.('meta[name="csrf-token"]')?.content || '' },
                body: JSON.stringify(body),
            }); } catch { throw new Error('No se recibió confirmación del servidor. Reintenta la misma operación o consulta el historial.'); }
            let data;
            try { data = await response.json(); }
            catch { throw new Error('No se recibió una confirmación válida. Reintenta la misma operación o consulta el historial.'); }
            if (!response.ok) throw new Error(Object.values(data.errors || {}).flat().join(' ') || 'No se pudo completar la solicitud. Revisa los datos e intenta nuevamente.');
            return data;
        },

        async openInvalidation(sale) {
            if (this.invalidating || this.invalidationLoading || !sale?.canInvalidate || !sale.invalidationUrl) return;
            this.invalidationLoading = true;
            try {
                const response = await fetch(sale.invalidationUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error('No se pudo abrir la invalidación. Revisa tus permisos e intenta nuevamente.');
                const data = await response.json();
                this.invalidation = data;
                this.invalidationForm = { ...data.defaults };
                this.$flux.modal('sale-invalidation').show();
            } catch (error) { this.showGenerationNotice(error.message || 'No se pudo cargar la solicitud.'); }
            finally { this.invalidationLoading = false; }
        },

        async prepareInvalidation() {
            if (this.invalidating || !this.invalidation.storeUrl || this.invalidation.event) return;
            if (!this.invalidationForm.confirmed) {
                this.showGenerationNotice('Confirma la solicitud de invalidación antes de continuar.');
                return;
            }
            this.invalidating = true;
            try {
                const payload = { ...this.invalidationForm, replacement: this.invalidationForm.reasonType === '2' ? null : this.invalidationForm.replacement };
                const result = await this.postGeneration(this.invalidation.storeUrl, payload);
                this.invalidation.event = result;
                this.showGenerationNotice(result.message);
                await this.loadHistory();
            } catch (error) { this.showGenerationNotice(error.message); }
            finally { this.invalidating = false; }
        },

        async transmitInvalidation() {
            const event = this.invalidation.event;
            if (this.invalidating || !event?.transmitUrl || event.applied) return;
            this.invalidating = true;
            try {
                const result = await this.postGeneration(event.transmitUrl);
                this.invalidation.event = result;
                if (this.generated?.id === result.id) this.generated = { ...this.generated, invalidationState: result.invalidationState };
                this.showGenerationNotice(result.message);
                await this.loadHistory();
            } catch (error) { this.showGenerationNotice(error.message); }
            finally { this.invalidating = false; }
        },

    };
}
