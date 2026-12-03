import assert from 'node:assert/strict';
import { test } from 'node:test';

globalThis.document = { addEventListener() {} };
const { createSaleWorkspace } = await import('./libreria-sale.js');

function workspace() {
    const sale = createSaleWorkspace({ cfpRequestsUrl: '/libreria/solicitudes-registro' });
    sale.$nextTick = () => {};
    sale.$flux = { modal: () => ({ show() {}, close() {} }) };
    return sale;
}
function request(id = 11) {
    return { id, version: 3, person: { id: null, name: 'Persona manual', documentType: '13', document: '012345678' }, discount: '10', requester: 'Registro', observation: 'Entregar en Registro.\nRetira la madre.', items: [101, 102].map((lineId, index) => ({
        lineId, productId: 2, code: 'CFP-01', name: 'Constancia', quantity: index + 1, observation: 'Notas, año 2027.\nCon firma.',
        netPrice: '1', tax: 'A', productType: 'S', priceType: 'F', unit: '99', stock: null, allowsDiscount: true,
    })) };
}

test('cfp import keeps repeated products as distinct protected details and preserves request version in billing', () => {
    const sale = workspace();
    sale.applyCfpRequest(request());
    assert.equal(sale.items.length, 2);
    assert.equal(sale.hasBillingClient, true);
    assert.equal(sale.client.id, null);
    assert.equal(sale.total, 305);
    assert.notEqual(sale.items[0].id, sale.items[1].id);
    const payload = sale.generationBase();
    assert.equal(payload.cfpRequestId, 11);
    assert.equal(payload.cfpRequestVersion, 3);
    assert.equal(payload.client.name, 'Persona manual');
    assert.equal(payload.document.discount, 10);
    assert.equal(payload.items[0].netPrice, null);
    assert.equal('registrationRequestId' in payload, false);
    assert.equal(sale.cfpRequest.observation, 'Entregar en Registro.\nRetira la madre.');
    assert.deepEqual(payload.items.map(item => item.cfpRequestLineId), [101, 102]);
    sale.items[0].quantity = 99;
    sale.changeProductQuantity(sale.items[0]);
    assert.equal(sale.items[0].quantity, 1);
    sale.addProduct({ id: 'other' }); sale.removeProduct(sale.items[0].id);
    assert.equal(sale.items.length, 2);
    assert.equal(sale.canEditPrice({ ...sale.items[0], priceType: 'V' }), false);
});

test('loading a request into a populated sale requires explicit replacement and resets payments and prior metadata', async () => {
    const sale = workspace();
    sale.items = [{ id: 'original', quantity: 1, price: 100 }];
    sale.payments[0].amount = '50';
    sale.cfpGet = async () => request();
    await sale.selectCfpRequest(11);
    assert.equal(sale.items[0].id, 'original');
    assert.equal(sale.cfpRequest, null);
    sale.confirmCfpReplacement();
    assert.equal(sale.cfpRequest.id, 11);
    assert.equal(sale.payments[0].amount, '');
    sale.newSale();
    assert.equal(sale.cfpRequest, null);
    assert.equal('cfpRequestId' in sale.generationBase(), false);
});

test('late cfp responses cannot replace a newer imported request or revive a reset sale', async () => {
    const sale = workspace(); const pending = [];
    sale.cfpGet = () => new Promise(resolve => pending.push(resolve));
    const old = sale.selectCfpRequest(11);
    const newer = sale.selectCfpRequest(12);
    pending[1](request(12)); await newer;
    pending[0](request(11)); await old;
    assert.equal(sale.cfpRequest.id, 12);
    sale.newSale();
    const late = sale.selectCfpRequest(13);
    sale.newSale(); pending[2](request(13)); await late;
    assert.equal(sale.cfpRequest, null);
    assert.equal(sale.items.length, 0);
});

test('failed request loading leaves the existing sale untouched and displays the server error', async () => {
    const sale = workspace(); sale.items = [{ id: 'original' }];
    sale.cfpGet = async () => { throw new Error('La solicitud ya fue cobrada.'); };
    await sale.selectCfpRequest(11);
    assert.equal(sale.cfpError, 'La solicitud ya fue cobrada.');
    assert.equal(sale.items[0].id, 'original');
});
