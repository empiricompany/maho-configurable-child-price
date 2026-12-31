// SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
// SPDX-License-Identifier: OSL-3.0

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const productScript = readFileSync(
    new URL('../../public/js/configurablechildprice/product.js', import.meta.url),
    'utf8',
);
class FakeEvent {
    constructor(type, init = {}) {
        this.type = type;
        Object.assign(this, init);
    }
}

function createProductHarness(options = {}) {
    const formEvents = [];
    const form = {
        dispatchEvent(event) {
            formEvents.push(event.type);
        },
    };
    const qtyInputs = options.qtyInputs ?? [];
    const foreignQtyInputs = options.foreignQtyInputs ?? [];
    const noticeAnchor = options.noticeAnchor ?? null;
    const createdElements = [];
    const optionsPrice = {
        showBothPrices: false,
        showIncludeTax: false,
        productPrice: 0,
        productOldPrice: 0,
        tierPrices: [],
        tierPricesInclTax: [],
        changes: {},
        reloads: 0,
        formatPrice(value) {
            return Number(value).toFixed(2);
        },
        changePrice(code, data) {
            this.changes[code] = data;
        },
        reload() {
            this.reloads++;
        },
    };
    const originalCalls = [];
    function Config() {}
    Config.prototype.reloadPrice = function () {
        originalCalls.push(this);
        return 123;
    };
    const document = {
        readyState: 'complete',
        getElementById(id) {
            return id === 'product_addtocart_form' ? form : null;
        },
        querySelector(selector) {
            if (selector === '.configurablechildprice-qty-increments') {
                return createdElements.find((element) => element.className.includes('configurablechildprice-qty-increments')) ?? null;
            }
            if (selector === '#product_addtocart_form .add-to-cart') {
                return noticeAnchor;
            }
            return null;
        },
        querySelectorAll(selector) {
            if (selector === '#product_addtocart_form input[name="qty"]') {
                return qtyInputs;
            }
            if (selector.includes('form[action*="/checkout/cart/add/"]') && selector.includes('input[name="qty"]')) {
                return foreignQtyInputs;
            }
            return [];
        },
        addEventListener() {},
        createElement(tagName) {
            if (tagName === 'div') {
                const element = { className: '', hidden: true, textContent: '' };
                createdElements.push(element);
                return element;
            }
            return { tagName: tagName.toUpperCase(), innerHTML: '', content: {} };
        },
    };
    const sandbox = {
        document,
        optionsPrice,
        Product: { Config },
        Event: FakeEvent,
        console,
    };
    sandbox.window = sandbox;
    if (options.opConfig !== undefined) {
        sandbox.opConfig = options.opConfig;
    }
    vm.runInNewContext(productScript, sandbox, { filename: 'product.js' });

    return { sandbox, optionsPrice, formEvents, originalCalls, createdElements };
}

function productInstance(settingsValue, overrides = {}) {
    return {
        config: {
            productId: 100,
            attributes: {
                5: {
                    options: [
                        { id: '10', products: ['201'] },
                        { id: '20', products: ['202'] },
                    ],
                },
            },
            childPrices: {
                201: { price: '9.0000', oldPrice: '10.0000' },
                202: { price: '18.0000', oldPrice: '20.0000' },
            },
            fromPrice: { price: '9.0000', oldPrice: '10.0000' },
            ...overrides,
        },
        settings: [{ config: { id: 5 }, value: settingsValue }],
    };
}

test('reloadPrice selects the child price and syncs percent custom options', () => {
    const harness = createProductHarness({
        opConfig: {
            config: {
                10: { type: 'percent', priceValue: 10, price: 2, excludeTax: 2, includeTax: 2 },
            },
            reloadCalls: 0,
            reloadPrice() {
                this.reloadCalls++;
            },
        },
    });

    const instance = productInstance('20');
    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);

    assert.equal(price, 18);
    assert.equal(harness.optionsPrice.productPrice, 18);
    assert.equal(harness.optionsPrice.productOldPrice, 20);
    assert.equal(harness.optionsPrice.changes.config.price, 0);
    assert.equal(harness.optionsPrice.changes.config.oldPrice, 0);
    assert.equal(harness.sandbox.opConfig.config[10].price, 1.8);
    assert.equal(harness.sandbox.opConfig.reloadCalls, 1);
    assert.equal(harness.optionsPrice.reloads, 1);
    assert.deepEqual(harness.formEvents, ['change']);
});

test('reloadPrice uses the From price while the selection is incomplete', () => {
    const harness = createProductHarness();
    const instance = productInstance('');

    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);

    assert.equal(price, 9);
    assert.equal(harness.optionsPrice.productPrice, 9);
    assert.equal(harness.optionsPrice.productOldPrice, 10);
});

test('reloadPrice falls back to the From price when a complete selection has no allowed child', () => {
    const harness = createProductHarness();
    const instance = productInstance('99');

    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);

    assert.equal(price, 9);
    assert.equal(harness.optionsPrice.productPrice, 9);
    assert.equal(harness.optionsPrice.productOldPrice, 10);
    assert.equal(harness.optionsPrice.reloads, 1);
    assert.deepEqual(harness.formEvents, ['change']);
});

test('reloadPrice resolves a two-attribute selection and falls back to From for a missing combination', () => {
    const harness = createProductHarness();
    const instance = productInstance('10', {
        attributes: {
            5: {
                options: [
                    { id: '10', products: ['201'] },
                    { id: '20', products: ['202'] },
                ],
            },
            6: {
                options: [
                    { id: '30', products: ['201'] },
                    { id: '31', products: ['202'] },
                ],
            },
        },
        childPrices: {
            201: { price: '10.0000', oldPrice: '20.0000' },
            202: { price: '50.0000', oldPrice: '60.0000' },
        },
        fromPrice: { price: '10.0000', oldPrice: '20.0000' },
    });
    instance.settings = [
        { config: { id: 5 }, value: '10' },
        { config: { id: 6 }, value: '30' },
    ];

    let price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);
    assert.equal(price, 10);
    assert.equal(harness.optionsPrice.productPrice, 10);
    assert.equal(harness.optionsPrice.productOldPrice, 20);

    instance.settings = [
        { config: { id: 5 }, value: '20' },
        { config: { id: 6 }, value: '30' },
    ];
    price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);
    assert.equal(price, 10);
    assert.equal(harness.optionsPrice.productPrice, 10);
    assert.equal(harness.optionsPrice.productOldPrice, 20);

    instance.settings = [
        { config: { id: 5 }, value: '20' },
        { config: { id: 6 }, value: '' },
    ];
    price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);
    assert.equal(price, 10);
    assert.equal(harness.optionsPrice.productPrice, 10);

    instance.settings = [
        { config: { id: 5 }, value: '20' },
        { config: { id: 6 }, value: '31' },
    ];
    price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);
    assert.equal(price, 50);
    assert.equal(harness.optionsPrice.productPrice, 50);
    assert.equal(harness.optionsPrice.productOldPrice, 60);
});

test('reloadPrice delegates to the original implementation without child prices', () => {
    const harness = createProductHarness();
    const instance = productInstance('', { childPrices: null });

    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);

    assert.equal(price, 123);
    assert.equal(harness.originalCalls.length, 1);
});

test('reloadPrice applies and clears the selected child quantity increments', () => {
    const attrs = {};
    const qtyInput = {
        value: '1',
        getAttribute(name) {
            return Object.hasOwn(attrs, name) ? attrs[name] : null;
        },
        setAttribute(name, value) {
            attrs[name] = String(value);
        },
        removeAttribute(name) {
            delete attrs[name];
        },
    };
    const foreignAttrs = {};
    const foreignQtyInput = {
        value: '1',
        getAttribute(name) {
            return Object.hasOwn(foreignAttrs, name) ? foreignAttrs[name] : null;
        },
        setAttribute(name, value) {
            foreignAttrs[name] = String(value);
        },
        removeAttribute(name) {
            delete foreignAttrs[name];
        },
    };
    const container = { inserted: [], insertBefore(element, anchor) { this.inserted.push({ element, anchor }); } };
    const anchor = { parentElement: container };
    const harness = createProductHarness({
        qtyInputs: [qtyInput],
        foreignQtyInputs: [foreignQtyInput],
        noticeAnchor: anchor,
    });

    const childWithIncrements = productInstance('20', {
        labels: { qtyIncrements: 'Increments of %s.' },
    });
    childWithIncrements.config.childPrices[202].qtyIncrements = '2';
    let price = harness.sandbox.Product.Config.prototype.reloadPrice.call(childWithIncrements);

    assert.equal(price, 18);
    assert.equal(qtyInput.value, '2');
    assert.equal(attrs.step, '2');
    assert.equal(attrs.min, '2');
    assert.equal(attrs['data-qty-increments'], '2');
    assert.equal(foreignQtyInput.value, '1');
    assert.deepEqual(foreignAttrs, {});
    assert.equal(container.inserted.length, 1);
    assert.equal(container.inserted[0].anchor, anchor);
    assert.equal(container.inserted[0].element.hidden, false);
    assert.equal(container.inserted[0].element.textContent, 'Increments of 2.');

    price = harness.sandbox.Product.Config.prototype.reloadPrice.call(productInstance('10'));
    assert.equal(price, 9);
    assert.equal(qtyInput.value, '1');
    assert.equal('step' in attrs, false);
    assert.equal('min' in attrs, false);
    assert.equal('data-qty-increments' in attrs, false);
    assert.equal(container.inserted[0].element.hidden, true);
    assert.equal(container.inserted[0].element.textContent, '');
});

test('reloadPrice restores the original quantity input attributes after increments', () => {
    const attrs = { step: '5', min: '5' };
    const qtyInput = {
        value: '5',
        getAttribute(name) {
            return Object.hasOwn(attrs, name) ? attrs[name] : null;
        },
        setAttribute(name, value) {
            attrs[name] = String(value);
        },
        removeAttribute(name) {
            delete attrs[name];
        },
    };
    const harness = createProductHarness({ qtyInputs: [qtyInput] });
    const childWithIncrements = productInstance('20');
    childWithIncrements.config.childPrices[202].qtyIncrements = '2';

    harness.sandbox.Product.Config.prototype.reloadPrice.call(childWithIncrements);
    assert.equal(qtyInput.value, '6');
    assert.equal(attrs.step, '2');
    assert.equal(attrs.min, '2');

    harness.sandbox.Product.Config.prototype.reloadPrice.call(productInstance('10'));
    assert.equal(qtyInput.value, '5');
    assert.equal(attrs.step, '5');
    assert.equal(attrs.min, '5');
    assert.equal('data-qty-increments' in attrs, false);
});
