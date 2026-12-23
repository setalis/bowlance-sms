import test from 'node:test';
import assert from 'node:assert/strict';
import { initCart } from '../../resources/js/cart.js';

const contact = {
    name: 'Test', phone: '+995555123456', email: 'test@example.org',
    promoCode: 'FRIEND', comment: 'No onion', personalDataConsent: true,
};
const delivery = {
    ...contact, deliveryType: 'delivery', deliveryTimeMode: 'scheduled', scheduledTime: '14:30',
    deliveryCity: 'Batumi', deliveryStreet: 'Test', deliveryHouse: '1',
    entrance: '2', floor: '3', apartment: '4', intercom: '5',
    courierComment: 'Ring twice', receiverPhone: '+995555123457', leaveAtDoor: true,
    paymentMethod: 'bank_transfer',
};

function restore(mode, overrides = {}, slots = ['14:30']) {
    return initCart().restoreCheckoutForm({}, {
        orderMode: 'delivery', step: 3, savedAt: Date.now(), formData: delivery, ...overrides,
    }, mode, slots);
}

test('delivery retains payment, address and step', () => {
    assert.deepEqual(restore('delivery'), { step: 3, formData: delivery });
});

test('switching to onsite keeps contact details and clears courier fields', () => {
    const { step, formData } = restore('onsite');
    assert.equal(step, 1);
    assert.equal(formData.deliveryType, 'dine_in');
    for (const [key, value] of Object.entries(contact)) assert.equal(formData[key], value);
    for (const key of ['deliveryCity', 'deliveryStreet', 'deliveryHouse', 'entrance', 'floor',
        'apartment', 'intercom', 'receiverPhone', 'courierComment']) assert.equal(formData[key], '');
    assert.equal(formData.leaveAtDoor, false);
    assert.equal(formData.paymentMethod, 'cash');
    assert.equal(formData.scheduledTime, '14:30');
});

test('pickup survives reopening but switching to delivery requires a fresh address', () => {
    const draft = { orderMode: 'onsite', formData: { ...delivery, deliveryType: 'pickup' } };
    assert.equal(restore('onsite', draft).formData.deliveryType, 'pickup');
    const { step, formData } = restore('delivery', draft);
    assert.equal(step, 1);
    assert.equal(formData.deliveryType, 'delivery');
    assert.equal(formData.deliveryStreet, '');
    assert.equal(formData.paymentMethod, 'cash');
});

test('unavailable slot returns customer to time selection', () => {
    const result = restore('delivery', {}, ['15:00']);
    assert.equal(result.step, 1);
    assert.equal(result.formData.scheduledTime, '15:00');
});

test('draft expires after one hour', () => {
    assert.ok(restore('delivery', { savedAt: Date.now() - 59 * 60000 }));
    assert.equal(restore('delivery', { savedAt: Date.now() - 61 * 60000 }), null);
});

for (const type of ['pickup', 'dine_in', 'delivery']) {
    test(type + ' sends appropriate fields and saves draft before reload on repeated 419', async t => {
        const events = [];
        const requests = [];
        let token = 'old';
        const meta = { getAttribute: () => token, setAttribute: (_, value) => { token = value; } };
        const globals = {
            document: { querySelector: () => meta },
            window: { dispatchEvent: e => events.push(e.type), location: { reload: () => events.push('reload') } },
            setTimeout: callback => callback(),
            fetch: async (url, options) => {
                events.push(url);
                if (url === '/csrf-token') return { ok: true, json: async () => ({ token: 'new' }) };
                requests.push(options);
                return { status: 419 };
            },
        };
        for (const [key, value] of Object.entries(globals)) {
            const original = Object.getOwnPropertyDescriptor(globalThis, key);
            t.after(() => {
                if (original) Object.defineProperty(globalThis, key, original);
                else delete globalThis[key];
            });
            globalThis[key] = value;
        }
        const cart = initCart();
        cart.items = [{ id: 1, quantity: 1 }];
        cart.isOrdersEnabled = () => true;
        cart.showNotification = () => {};
        await cart.checkout({ ...delivery, deliveryType: type, verification_method: 'callback' });
        assert.deepEqual(events, ['/orders', '/csrf-token', '/orders', 'save-checkout-draft', 'reload']);
        assert.equal(requests[1].headers['X-CSRF-TOKEN'], 'new');
        assert.equal(requests[0].body, requests[1].body);
        const body = JSON.parse(requests[0].body);
        assert.equal(body.delivery_type, type);
        assert.equal(body.payment_method, type === 'delivery' ? 'bank_transfer' : 'cash');
        assert.equal(body.delivery_street, type === 'delivery' ? 'Test' : null);
        assert.equal(body.leave_at_door, type === 'delivery');
        assert.equal(body.receiver_phone, type === 'delivery' ? delivery.receiverPhone : null);
        assert.equal(cart.items.length, 1);
    });
}
