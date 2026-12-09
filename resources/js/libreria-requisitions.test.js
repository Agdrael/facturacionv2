import assert from 'node:assert/strict';
import { test } from 'node:test';

globalThis.document = { addEventListener() {} };
globalThis.window = { location: { origin: 'http://localhost' } };
const { createSaleWorkspace } = await import('./libreria-sale.js');

function requisition() {
    const state = createSaleWorkspace({ requisition: true,
        documents: [{ codigo: '01' }], operations: [{ codigo: '1' }], paymentMethods: [{ codigo: '01' }],
        defaultClient: { id: 1, name: 'Asociacion Institucion Salesiana', documents: {} } });
    state.$flux = { modal: () => ({ show() {}, close() {} }) };
    state.$nextTick = () => {};
    state.$watch = () => {};
    state.init();
    return state;
}

const product = { id: 'product-1', productId: 1, name: 'Cuaderno', productType: 'B', price: 1130, netPrice: '10', stock: { total: 8 }, discountAllowed: true, canSelect: true };

test('requisitions keep independent repeated lines and reserve their combined stock', () => {
    const state = requisition();
    state.addProduct(product, 3);
    state.addProduct(product, 4);
    assert.equal(state.items.length, 2);
    assert.notEqual(state.items[0].lineKey, state.items[1].lineKey);
    assert.equal(state.catalogQuantity(product), 7);
    assert.equal(state.stockLimit(product), 1);
    state.addProduct(product, 2);
    assert.equal(state.items.length, 2);
    assert.equal(state.document.discount, 20);
    state.newSale();
    assert.equal(state.document.discount, 20);
    assert.equal(state.client.name, 'Asociacion Institucion Salesiana');
});

test('metadata is independent per line and only serialized into requisition fields', () => {
    const state = requisition();
    state.addProduct(product);
    state.addProduct(product);
    state.editInternal(state.items[0]);
    state.internalDraft = {
        department: { id: 42, name: 'Administración' },
        requester: { id: 'E1', name: 'José' }, authorizer: { id: 'E2', name: 'María' },
        observation: 'Uso interno',
    };
    state.saveInternal();
    assert.equal(state.internalComplete(state.items[0]), true);
    assert.equal(state.internalComplete(state.items[1]), false);
    state.observation = 'Nota general privada';
    const payload = state.generationBase();
    assert.equal(payload.items[0].requesterId, 'E1');
    assert.equal(payload.items[0].internalObservation, 'Uso interno');
    assert.equal(payload.items[0].discount, 0);
    assert.equal(payload.observation, null);
    assert.equal(payload.internalObservation, 'Nota general privada');
    assert.equal(payload.operation, '1');
});

test('package imports expand distinct lines and leave individual metadata pending', async () => {
    const state = requisition();
    state.addProduct(product, 1);
    globalThis.fetch = async () => ({ ok: true, json: async () => ({ products: [{ ...product, quantity: 2 }] }) });
    await state.addPackage({ canSelect: true, detailUrl: '/package/1' });
    assert.equal(state.items.length, 2);
    assert.equal(state.items[0].quantity, 1);
    assert.equal(state.items[1].quantity, 2);
    assert.equal(state.items.every(line => !state.internalComplete(line)), true);
});

test('internal selectors restore each product selection and keep cancelled changes out of the line', () => {
    const state = requisition();
    state.addProduct(product);
    state.addProduct(product);
    state.editInternal(state.items[0]);
    const department = { id: 42, name: 'Administración', code: '42' };
    const requester = { id: 'E1', name: 'José', code: '1' };
    const authorizer = { id: 'E2', name: 'María', code: '2' };
    state.chooseInternal('department', department);
    state.chooseInternal('requester', requester);
    state.chooseInternal('authorizer', authorizer);
    state.saveInternal();
    assert.equal(state.internalProduct().id, state.items[0].id);
    state.editInternal(state.items[1]);
    assert.deepEqual(state.internalValues, { department: '', requester: '', authorizer: '' });
    assert.deepEqual(state.internalDraft, {});
    state.chooseInternal('department', { id: 7, name: 'Otro departamento', code: '7' });
    state.editInternal(state.items[0]);
    assert.deepEqual(state.internalValues, { department: '42', requester: 'E1', authorizer: 'E2' });
    assert.deepEqual(state.internalDraft.department, department);
    assert.equal(state.items[1].internal.department, undefined);
});
test('requisitions preserve the selected credit operation and terms while keeping their fixed fiscal values', () => {
    const state = requisition();
    state.addProduct(product);
    state.operation = '2';
    state.installments = 4;
    state.term = '02';
    state.document.type = '03';
    state.document.discount = 0;

    const payload = state.generationBase();

    assert.equal(payload.operation, '2');
    assert.equal(payload.installments, 4);
    assert.equal(payload.term, '02');
    assert.equal(payload.document.type, '01');
    assert.equal(payload.document.discount, 20);
    state.newSale();
    assert.equal(state.operation, '1');
    assert.equal(state.document.discount, 20);
});