export function createVatBookReview(config) {
    return {
        config,
        documentType: config.documentType || '03',
        filters: '',
        busy: false,
        documentBusy: false,
        reviewData: null,
        documentData: null,
        documentLabel: '',
        error: '',
        documentError: '',
        notice: '',
        search: '',
        page: 1,
        expanded: null,

        get matchingIssues() {
            const term = this.search.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
            return (this.reviewData?.issues || []).filter(issue =>
                [issue.number, issue.uuid, issue.client, ...issue.messages].join(' ').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().includes(term));
        },
        get pages() { return Math.max(1, Math.ceil(this.matchingIssues.length / 20)); },
        get visibleIssues() { return this.matchingIssues.slice((this.page - 1) * 20, this.page * 20); },
        get diagnosticUrl() { return this.url(this.config.diagnosticUrl); },
        get documentText() { return this.documentData ? JSON.stringify(this.documentData.document, null, 2) : ''; },

        url(base) {
            const url = new URL(base, window.location.origin);
            url.search = this.filters;
            return url.toString();
        },

        async failure(response) {
            let payload = null;
            try { payload = await response.json(); } catch { /* A session redirect may return HTML. */ }
            const message = response.status === 403 ? 'Tu cuenta ya no tiene permiso para consultar este reporte.'
                : response.status === 401 || response.redirected ? 'Tu sesión cambió. Actualiza la página e inicia sesión nuevamente.'
                    : response.status === 404 ? 'El documento no está disponible para el período seleccionado. Vuelve a comprobar.'
                        : Object.values(payload?.errors || {}).flat().join(' ') || 'No se pudo completar la consulta. Reintenta.';
            const error = new Error(message);
            error.payload = payload;
            error.userFacing = true;
            return error;
        },

        async inspect() {
            const response = await fetch(this.url(this.config.reviewUrl), {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store',
            });
            if (!response.ok || response.redirected || !response.headers.get('content-type')?.includes('application/json')) throw await this.failure(response);
            const data = await response.json();
            if (typeof data.ready !== 'boolean' || !Array.isArray(data.issues)) throw new Error('La revisión no devolvió un diagnóstico válido. Reintenta.');
            this.reviewData = data;
            this.search = '';
            this.page = 1;
            this.expanded = null;
            return data;
        },

        showReview() {
            this.$flux.modal('report-error').close();
            this.$flux.modal('report-vat-book').close();
            this.$flux.modal('vat-book-review').show();
        },

        async review(form = null) {
            if (this.busy || this.documentBusy) return;
            if (form) this.filters = new URLSearchParams(new FormData(form)).toString();
            if (!this.filters) return;
            this.busy = true;
            this.error = '';
            this.notice = '';
            try {
                await this.inspect();
                this.showReview();
            } catch (error) {
                this.error = error.userFacing ? error.message : 'No se pudo revisar el período. Comprueba la conexión y reintenta.';
            } finally { this.busy = false; }
        },

        async generate(form) {
            if (this.busy || this.documentBusy) return;
            this.filters = new URLSearchParams(new FormData(form)).toString();
            this.busy = true;
            this.error = '';
            this.notice = '';
            try {
                const data = await this.inspect();
                if (!data.ready || data.issues.length) { this.showReview(); return; }
                await this.download();
            } catch (error) {
                await this.handleExportError(error);
            } finally { this.busy = false; }
        },

        async generateReviewed() {
            if (this.busy || this.documentBusy || !this.reviewData?.ready || this.reviewData.issues.length) return;
            this.busy = true;
            this.error = '';
            this.notice = '';
            try { await this.download(); }
            catch (error) { await this.handleExportError(error); }
            finally { this.busy = false; }
        },

        async download() {
            const response = await fetch(this.url(this.config.downloadUrl), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
            const contentType = response.headers.get('content-type') || '';
            if (!response.ok || response.redirected || !['application/pdf', 'text/csv', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'].some(type => contentType.includes(type))) throw await this.failure(response);
            const filters = new URLSearchParams(this.filters);
            const archive = contentType.includes('application/zip');
            this.save(await response.blob(), `libro-iva-${filters.get('document_type')}-${filters.get('from')}-${filters.get('to')}.${archive ? 'zip' : filters.get('format')}`);
            this.notice = archive ? 'Descarga completada: el ZIP contiene el detalle y cada resumen en archivos separados.' : 'Libro generado y descargado correctamente.';
        },

        save(blob, filename) {
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = filename;
            document.body.appendChild(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 60000);
        },

        async handleExportError(error) {
            this.error = error.userFacing ? error.message : 'No se pudo generar el libro. Comprueba la conexión y reintenta.';
            if (error.payload?.errors?.vat_book_review) {
                try { await this.inspect(); this.showReview(); }
                catch { /* Preserve the original error and offer another manual check. */ }
            }
        },

        async openDocument(issue) {
            if (this.busy || this.documentBusy) return;
            this.documentBusy = true;
            this.documentData = null;
            this.documentError = '';
            this.documentLabel = issue.number || `Registro #${issue.id}`;
            this.$flux.modal('vat-book-review').close();
            this.$flux.modal('vat-book-document').show();
            try {
                const response = await fetch(this.url(this.config.documentUrl.replace('__id__', String(issue.id))), {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store',
                });
                if (!response.ok || response.redirected || !response.headers.get('content-type')?.includes('application/json')) throw await this.failure(response);
                this.documentData = await response.json();
            } catch (error) { this.documentError = error.userFacing ? error.message : 'No se pudo consultar el documento. Comprueba la conexión y reintenta.'; }
            finally { this.documentBusy = false; }
        },

        backToReview() {
            this.$flux.modal('vat-book-document').close();
            this.$flux.modal('vat-book-review').show();
        },
    };
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('vatBookReview', createVatBookReview);
});
