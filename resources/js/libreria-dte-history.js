import { createInvalidationState } from './libreria-invalidation.js';

export function createDteHistoryState() {
    return {
        ...createInvalidationState(),
        generationNotice: '', jsonLoading: false,

        showGenerationNotice(message) {
            this.generationNotice = message;
            this.$flux.modal('dte-history-notice').show();
        },

        async loadHistory() {
            await this.$wire.refresh();
        },

        async downloadJson(url) {
            if (this.jsonLoading) return;
            this.jsonLoading = true;
            try {
                const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error('No se pudo descargar el JSON. Revisa tus permisos y vuelve a intentarlo.');
                const blob = await response.blob();
                const objectUrl = URL.createObjectURL(blob);
                const link = document.createElement('a');
                link.href = objectUrl;
                link.download = response.headers.get('Content-Disposition')?.match(/filename="([^"]+)"/)?.[1] || 'DTE.json';
                document.body.appendChild(link);
                link.click();
                link.remove();
                setTimeout(() => URL.revokeObjectURL(objectUrl), 60000);
            } catch (error) {
                this.showGenerationNotice(error.message || 'No se pudo descargar el JSON.');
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
