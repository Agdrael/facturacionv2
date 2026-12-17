import { createInvalidationState } from './libreria-invalidation.js';

export function createDteHistoryState() {
    return {
        ...createInvalidationState(),
        generationNotice: '', jsonContent: '', jsonNumber: '', jsonLoading: false,

        showGenerationNotice(message) {
            this.generationNotice = message;
            this.$flux.modal('dte-history-notice').show();
        },

        async loadHistory() {
            await this.$wire.refresh();
        },

        async openJson(url, number) {
            if (this.jsonLoading) return;
            this.jsonLoading = true;
            this.jsonContent = '';
            this.jsonNumber = number;
            try {
                const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error('No se pudo consultar el JSON. Revisa tus permisos y vuelve a intentarlo.');
                this.jsonContent = JSON.stringify(await response.json(), null, 2);
                this.$flux.modal('dte-history-json').show();
            } catch (error) {
                this.showGenerationNotice(error.message || 'No se pudo cargar el JSON.');
            } finally {
                this.jsonLoading = false;
            }
        },
    };
}

if (typeof document !== 'undefined') {
    document.addEventListener('alpine:init', () => {
        window.Alpine.data('dteHistory', createDteHistoryState);
    });
}
