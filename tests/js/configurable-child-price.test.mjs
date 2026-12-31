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
const adminScript = readFileSync(
    new URL('../../public/js/configurablechildprice/admin-product.js', import.meta.url),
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

class FakeClassList {
    constructor() {
        this.classes = new Set();
    }

    contains(name) {
        return this.classes.has(name);
    }

    toggle(name, force) {
        if (force === undefined ? !this.classes.has(name) : force) {
            this.classes.add(name);
        } else {
            this.classes.delete(name);
        }
    }
}

class FakeNode {
    constructor(tagName = 'div') {
        this.tagName = tagName.toUpperCase();
        this.children = [];
        this.parentNode = null;
        this.classList = new FakeClassList();
    }

    get nextSibling() {
        if (!this.parentNode) {
            return null;
        }
        const index = this.parentNode.children.indexOf(this);
        return this.parentNode.children[index + 1] ?? null;
    }

    appendChild(child) {
        child.parentNode = this;
        this.children.push(child);
        return child;
    }

    insertBefore(node, reference) {
        node.parentNode = this;
        const index = reference ? this.children.indexOf(reference) : -1;
        if (index === -1) {
            this.children.push(node);
        } else {
            this.children.splice(index, 0, node);
        }
        return node;
    }

    removeChild(node) {
        const index = this.children.indexOf(node);
        if (index !== -1) {
            this.children.splice(index, 1);
        }
        node.parentNode = null;
        return node;
    }
}

class HTMLInputElement extends FakeNode {
    constructor() {
        super('input');
        this.type = 'text';
        this.name = '';
        this.value = '';
        this.disabled = false;
        this.checked = false;
    }
}

class HTMLSelectElement extends FakeNode {
    constructor() {
        super('select');
        this.name = '';
        this.value = '';
        this.disabled = false;
    }
}

class HTMLTextAreaElement extends FakeNode {
    constructor() {
        super('textarea');
        this.name = '';
        this.value = '';
        this.disabled = false;
    }
}

class HTMLButtonElement extends FakeNode {
    constructor() {
        super('button');
        this.name = '';
        this.value = '';
        this.disabled = false;
    }
}

function createAdminHarness(globalEnabled, initialMode, options = {}) {
    const container = new FakeNode('div');
    const priceInput = new HTMLInputElement();
    priceInput.name = 'price';
    priceInput.value = '999';
    container.appendChild(priceInput);

    const modeSelect = {
        value: initialMode,
        listeners: [],
        addEventListener(type, callback) {
            if (type === 'change') {
                this.listeners.push(callback);
            }
        },
    };
    const documentListeners = {};
    const document = {
        readyState: options.readyState ?? 'complete',
        getElementById(id) {
            if (id === 'configurable_child_price_mode') {
                return modeSelect;
            }
            return id === 'price' ? priceInput : null;
        },
        querySelector() {
            return null;
        },
        addEventListener(type, callback) {
            documentListeners[type] = callback;
        },
        createElement(tagName) {
            return tagName === 'input' ? new HTMLInputElement() : new FakeNode(tagName);
        },
    };
    const sandbox = {
        document,
        HTMLInputElement,
        HTMLSelectElement,
        HTMLTextAreaElement,
        HTMLButtonElement,
        console,
    };
    if (!options.deferConfig) {
        sandbox.configurableChildPriceAdmin = { globalEnabled };
    }
    sandbox.window = sandbox;
    vm.runInNewContext(adminScript, sandbox, { filename: 'admin-product.js' });

    return {
        container,
        priceInput,
        modeSelect,
        setGlobalConfig(value) {
            sandbox.configurableChildPriceAdmin = { globalEnabled: value };
        },
        fireDomContentLoaded() {
            document.readyState = 'complete';
            if (typeof documentListeners.DOMContentLoaded === 'function') {
                documentListeners.DOMContentLoaded();
            }
        },
    };
}

test('admin lock disables price fields and mirrors their value in child mode', () => {
    const harness = createAdminHarness(false, '1');

    assert.equal(harness.priceInput.disabled, true);
    const mirror = harness.container.children.find((child) => child.type === 'hidden');
    assert.ok(mirror);
    assert.equal(mirror.name, 'price');
    assert.equal(mirror.value, '999');

    harness.modeSelect.value = '0';
    harness.modeSelect.listeners.forEach((listener) => listener());

    assert.equal(harness.priceInput.disabled, false);
    assert.equal(harness.container.children.some((child) => child.type === 'hidden'), false);
});

test('admin lock follows the global setting when the product uses the global mode', () => {
    const harness = createAdminHarness(true, '0');

    assert.equal(harness.priceInput.disabled, true);
    assert.equal(harness.container.children.filter((child) => child.type === 'hidden').length, 1);
});

test('admin lock reads the global setting after the content template initializes it', () => {
    const harness = createAdminHarness(undefined, '0', { deferConfig: true, readyState: 'loading' });

    assert.equal(harness.priceInput.disabled, false);
    harness.setGlobalConfig(true);
    harness.fireDomContentLoaded();

    assert.equal(harness.priceInput.disabled, true);
    assert.equal(harness.container.children.filter((child) => child.type === 'hidden').length, 1);
});
