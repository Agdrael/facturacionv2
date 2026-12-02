import assert from 'node:assert/strict';
import { test } from 'node:test';

globalThis.document = { addEventListener() {} };
const { createSaleWorkspace } = await import('./libreria-sale.js');

function workspace() {
    const sale = createSaleWorkspace({ registrationRequestsUrl: '/libreria/solicitudes-registro' });
    sale.$nextTick = () => {};
    sale.$flux = { modal: () => ({ show() {}, close() {} }) };
    return sale;
}
function request(id = 11) {
    return { id, version: 3, student: { name: 'Alumno', code: '501' }, requester: 'Registro', observation: 'Entregar en Registro.\nRetira la madre.', items: [101, 102].map((lineId, index) => ({
        lineId, productId: 2, code: 'REG-01', name: 'Constancia', quantity: index + 1, observation: 'Notas, año 2027.\nCon firma.',
        netPrice: '1', tax: 'A', productType: 'S', priceType: 'F', unit: '99', stock: null, allowsDiscount: false,
    })) };
}

test('registry import keeps repeated products as distinct protected details and preserves request version in billing', () => {
    const sale = workspace();
    sale.applyRegistrationRequest(request());
    assert.equal(sale.items.length, 2);
    assert.equal(sale.total, 339);
    assert.notEqual(sale.items[0].id, sale.items[1].id);
    const payload = sale.generationBase();
    assert.equal(payload.registrationRequestId, 11);
    assert.equal(payload.registrationRequestVersion, 3);
    assert.equal(sale.registrationRequest.observation, 'Entregar en Registro.\nRetira la madre.');
    assert.deepEqual(payload.items.map(item => item.registrationRequestLineId), [101, 102]);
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
    sale.registrationGet = async () => request();
    await sale.selectRegistrationRequest(11);
    assert.equal(sale.items[0].id, 'original');
    assert.equal(sale.registrationRequest, null);
    sale.confirmRegistrationReplacement();
    assert.equal(sale.registrationRequest.id, 11);
    assert.equal(sale.payments[0].amount, '');
    sale.newSale();
    assert.equal(sale.registrationRequest, null);
    assert.equal('registrationRequestId' in sale.generationBase(), false);
});

test('late registry responses cannot replace a newer imported request or revive a reset sale', async () => {
    const sale = workspace(); const pending = [];
    sale.registrationGet = () => new Promise(resolve => pending.push(resolve));
    const old = sale.selectRegistrationRequest(11);
    const newer = sale.selectRegistrationRequest(12);
    pending[1](request(12)); await newer;
    pending[0](request(11)); await old;
    assert.equal(sale.registrationRequest.id, 12);
    sale.newSale();
    const late = sale.selectRegistrationRequest(13);
    sale.newSale(); pending[2](request(13)); await late;
    assert.equal(sale.registrationRequest, null);
    assert.equal(sale.items.length, 0);
});

test('failed request loading leaves the existing sale untouched and displays the server error', async () => {
    const sale = workspace(); sale.items = [{ id: 'original' }];
    sale.registrationGet = async () => { throw new Error('La solicitud ya fue cobrada.'); };
    await sale.selectRegistrationRequest(11);
    assert.equal(sale.registrationError, 'La solicitud ya fue cobrada.');
    assert.equal(sale.items[0].id, 'original');
});
