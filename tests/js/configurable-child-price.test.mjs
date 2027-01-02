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

function createFakeDomNode(tagName) {
    const node = {
        tagName: String(tagName).toUpperCase(),
        nodeType: 1,
        className: '',
        id: '',
        children: [],
        parentNode: null,
        _text: null,
        appendChild(child) {
            if (child.parentNode && typeof child.parentNode.removeChild === 'function') {
                child.parentNode.removeChild(child);
            }
            child.parentNode = this;
            this.children.push(child);
            this._text = null;
            return child;
        },
        removeChild(child) {
            const index = this.children.indexOf(child);
            if (index >= 0) {
                this.children.splice(index, 1);
            }
            child.parentNode = null;
            return child;
        },
        remove() {
            if (this.parentNode && typeof this.parentNode.removeChild === 'function') {
                this.parentNode.removeChild(this);
            }
        },
        querySelector(selector) {
            return this.querySelectorAll(selector)[0] ?? null;
        },
        querySelectorAll(selector) {
            const className = selector.startsWith('.') ? selector.slice(1) : null;
            const matches = [];
            const visit = (current) => {
                for (const child of current.children || []) {
                    if (className && String(child.className || '').split(/\s+/).includes(className)) {
                        matches.push(child);
                    }
                    if (child.children?.length) {
                        visit(child);
                    }
                }
            };
            visit(this);
            return matches;
        },
        closest() {
            return null;
        },
    };
    Object.defineProperty(node, 'textContent', {
        get() {
            if (this._text !== null) {
                return this._text;
            }
            return this.children.map((child) => child.textContent ?? '').join('');
        },
        set(value) {
            this._text = String(value);
            this.children = [];
        },
    });
    return node;
}

function createFakeOptionInput({ type, optionId, valueId, labelText, checked = false }) {
    const label = createFakeDomNode('label');
    label.textContent = `${labelText} `;
    const input = {
        type,
        optionId,
        value: String(valueId),
        id: `options_${optionId}_${valueId}`,
        checked,
        labels: [label],
        parentElement: label,
        attributes: { price: '0' },
        hasAttribute(name) {
            return Object.hasOwn(this.attributes, name);
        },
        setAttribute(name, value) {
            this.attributes[name] = String(value);
        },
        getAttribute(name) {
            return Object.hasOwn(this.attributes, name) ? this.attributes[name] : null;
        },
        closest() {
            return null;
        },
    };
    return { input, label };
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
    const optionInputs = options.optionInputs ?? [];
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
            const optionMatch = selector.match(/^\.product-custom-option\[name\^="options\[(\d+)\]"\]$/);
            if (optionMatch) {
                return optionInputs.filter((input) => String(input.optionId) === optionMatch[1]
                    && (!input.name || input.name.startsWith('options[')));
            }
            const fileMatch = selector.match(/^input\.product-custom-option\[type="file"\]\[name="options_(\d+)_file"\]$/);
            if (fileMatch) {
                return optionInputs.filter((input) => String(input.optionId) === fileMatch[1] && input.type === 'file');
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
            if (tagName === 'span') {
                return createFakeDomNode('span');
            }
            return { tagName: tagName.toUpperCase(), innerHTML: '', content: {} };
        },
        createTextNode(text) {
            return { nodeType: 3, textContent: String(text), parentNode: null };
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

test('reloadPrice updates percent price notices for file options around a free child', () => {
    const dt = createFakeDomNode('dt');
    const label = createFakeDomNode('label');
    label.textContent = 'File finish ';
    dt.appendChild(label);
    const dd = createFakeDomNode('dd');
    dd.previousElementSibling = dt;
    const fileInput = {
        type: 'file',
        optionId: 12,
        name: 'options_12_file',
        value: '',
        parentElement: dd,
        attributes: {},
        hasAttribute(name) {
            return Object.hasOwn(this.attributes, name);
        },
        setAttribute(name, value) {
            this.attributes[name] = String(value);
        },
        getAttribute(name) {
            return Object.hasOwn(this.attributes, name) ? this.attributes[name] : null;
        },
        closest(selector) {
            return selector === 'dd' ? dd : null;
        },
    };
    const harness = createProductHarness({
        optionInputs: [fileInput],
        opConfig: {
            config: {
                12: { type: 'percent', priceValue: 10, price: 0, excludeTax: 0, includeTax: 0 },
            },
            reloadPrice() {},
        },
    });
    harness.optionsPrice.showIncludeTax = true;
    const makeInstance = (selectedValue) => productInstance(selectedValue, {
        childPrices: {
            201: { price: '0.0000', oldPrice: '0.0000' },
            202: { price: '100.0000', oldPrice: '100.0000' },
        },
        fromPrice: { price: '0.0000', oldPrice: '0.0000' },
        labels: { inclTax: 'Incl. Tax' },
        taxConfig: {
            includeTax: false,
            showIncludeTax: true,
            showBothPrices: false,
            currentTax: 0,
            defaultTax: 0,
        },
    });
    const freeInstance = makeInstance('10');
    const paidInstance = makeInstance('20');

    assert.equal(harness.sandbox.Product.Config.prototype.reloadPrice.call(freeInstance), 0);
    assert.equal(dt.querySelector('.price-notice'), null);

    assert.equal(harness.sandbox.Product.Config.prototype.reloadPrice.call(paidInstance), 100);
    assert.equal(dt.querySelector('.price-notice')?.textContent, '+10.00');

    assert.equal(harness.sandbox.Product.Config.prototype.reloadPrice.call(freeInstance), 0);
    assert.equal(dt.querySelector('.price-notice'), null);
});

test('reloadPrice keeps a dash inside a select option title when there is no price suffix', () => {
    const optionAttributes = {};
    const option = {
        value: '501',
        textContent: 'Confezione - Regalo ',
        dataset: {},
        setAttribute(name, value) {
            optionAttributes[name] = String(value);
        },
        getAttribute(name) {
            return Object.hasOwn(optionAttributes, name) ? optionAttributes[name] : null;
        },
    };
    const select = {
        type: 'select-one',
        optionId: 10,
        name: 'options[10]',
        options: [option],
        value: '501',
        attributes: {},
        hasAttribute(name) {
            return Object.hasOwn(this.attributes, name);
        },
        setAttribute(name, value) {
            this.attributes[name] = String(value);
        },
        getAttribute(name) {
            return Object.hasOwn(this.attributes, name) ? this.attributes[name] : null;
        },
        closest() {
            return null;
        },
    };
    const harness = createProductHarness({
        optionInputs: [select],
        opConfig: {
            config: {
                10: {
                    501: { type: 'percent', priceValue: 10, price: 0, excludeTax: 0, includeTax: 0 },
                },
            },
            reloadPrice() {},
        },
    });
    const instance = productInstance('20', {
        childPrices: {
            201: { price: '0.0000', oldPrice: '0.0000' },
            202: { price: '100.0000', oldPrice: '100.0000' },
        },
        fromPrice: { price: '0.0000', oldPrice: '0.0000' },
        labels: { inclTax: 'Incl. Tax' },
        taxConfig: {
            includeTax: false,
            showIncludeTax: true,
            showBothPrices: false,
            currentTax: 0,
            defaultTax: 0,
        },
    });

    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);

    assert.equal(price, 100);
    assert.equal(option.dataset.configurableChildPriceTitle, 'Confezione - Regalo');
    assert.equal(option.textContent, 'Confezione - Regalo +10.00');
});

test('reloadPrice creates and removes percent price notices for checkbox and radio around a free child', () => {
    const checkbox = createFakeOptionInput({
        type: 'checkbox',
        optionId: 10,
        valueId: 501,
        labelText: 'Checkbox finish',
    });
    const radio = createFakeOptionInput({
        type: 'radio',
        optionId: 11,
        valueId: 601,
        labelText: 'Radio finish',
    });
    const harness = createProductHarness({
        optionInputs: [checkbox.input, radio.input],
        opConfig: {
            config: {
                10: {
                    501: { type: 'percent', priceValue: 10, price: 0, excludeTax: 0, includeTax: 0 },
                },
                11: {
                    601: { type: 'percent', priceValue: 10, price: 0, excludeTax: 0, includeTax: 0 },
                },
            },
            reloadPrice() {},
        },
    });
    harness.optionsPrice.showIncludeTax = true;
    const freeInstance = productInstance('10', {
        childPrices: {
            201: { price: '0.0000', oldPrice: '0.0000' },
            202: { price: '100.0000', oldPrice: '100.0000' },
        },
        fromPrice: { price: '0.0000', oldPrice: '0.0000' },
        labels: { inclTax: 'Incl. Tax' },
        taxConfig: {
            includeTax: false,
            showIncludeTax: true,
            showBothPrices: false,
            currentTax: 0,
            defaultTax: 0,
        },
    });
    const paidInstance = productInstance('20', {
        childPrices: {
            201: { price: '0.0000', oldPrice: '0.0000' },
            202: { price: '100.0000', oldPrice: '100.0000' },
        },
        fromPrice: { price: '0.0000', oldPrice: '0.0000' },
        labels: { inclTax: 'Incl. Tax' },
        taxConfig: {
            includeTax: false,
            showIncludeTax: true,
            showBothPrices: false,
            currentTax: 0,
            defaultTax: 0,
        },
    });

    assert.equal(harness.sandbox.Product.Config.prototype.reloadPrice.call(freeInstance), 0);
    assert.equal(checkbox.label.querySelector('.price-notice'), null);
    assert.equal(radio.label.querySelector('.price-notice'), null);

    assert.equal(harness.sandbox.Product.Config.prototype.reloadPrice.call(paidInstance), 100);
    assert.equal(checkbox.label.querySelector('.price-notice')?.textContent, '+10.00');
    assert.equal(radio.label.querySelector('.price-notice')?.textContent, '+10.00');

    assert.equal(harness.sandbox.Product.Config.prototype.reloadPrice.call(freeInstance), 0);
    assert.equal(checkbox.label.querySelector('.price-notice'), null);
    assert.equal(radio.label.querySelector('.price-notice'), null);
});

test('reloadPrice rounds half-cent percent option amounts like Store::roundPrice', () => {
    const harness = createProductHarness({
        opConfig: {
            config: {
                10: { type: 'percent', priceValue: 10, price: 0, excludeTax: 0, includeTax: 0 },
            },
            reloadPrice() {},
        },
    });
    const instance = productInstance('20', {
        childPrices: {
            201: { price: '0.0000', oldPrice: '0.0000' },
            202: { price: '100.7500', oldPrice: '100.7500' },
        },
        fromPrice: { price: '0.0000', oldPrice: '0.0000' },
        taxConfig: {
            includeTax: false,
            showIncludeTax: true,
            showBothPrices: false,
            currentTax: 0,
            defaultTax: 0,
            pricePrecision: 2,
        },
    });

    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);

    assert.equal(price, 100.75);
    assert.equal(harness.sandbox.opConfig.config[10].price, 10.075);
    assert.equal(harness.sandbox.opConfig.config[10].excludeTax, 10.08);
    assert.equal(harness.sandbox.opConfig.config[10].includeTax, 10.08);
});

test('reloadPrice calculates percent options on the unrounded converted child price', () => {
    const harness = createProductHarness({
        opConfig: {
            config: {
                10: { type: 'percent', priceValue: 25, price: 0, excludeTax: 0, includeTax: 0 },
            },
            reloadPrice() {},
        },
    });
    const taxConfig = {
        includeTax: false,
        showIncludeTax: true,
        showBothPrices: false,
        currentTax: 0,
        defaultTax: 0,
        pricePrecision: 2,
    };
    const childPrices = {
        201: { price: '11.2600', oldPrice: '11.2600', percentBase: 11.256 },
        202: { price: '11.2600', oldPrice: '11.2600', percentBase: 11.256 },
    };
    const selected = productInstance('20', {
        childPrices,
        fromPrice: { price: '11.2600', oldPrice: '11.2600', percentBase: 11.256 },
        taxConfig,
    });

    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(selected);

    assert.equal(price, 11.26);
    assert.ok(Math.abs(harness.sandbox.opConfig.config[10].price - 2.814) < 1e-12);
    assert.equal(harness.sandbox.opConfig.config[10].excludeTax, 2.81);
    assert.equal(harness.sandbox.opConfig.config[10].includeTax, 2.81);

    const from = productInstance('', {
        childPrices,
        fromPrice: { price: '11.2600', oldPrice: '11.2600', percentBase: 11.256 },
        taxConfig,
    });
    harness.sandbox.Product.Config.prototype.reloadPrice.call(from);
    assert.equal(harness.sandbox.opConfig.config[10].excludeTax, 2.81);
    assert.equal(harness.sandbox.opConfig.config[10].includeTax, 2.81);
});

test('reloadPrice does not round the percent option base price before tax rounding', () => {
    const harness = createProductHarness({
        opConfig: {
            config: {
                10: { type: 'percent', priceValue: 1.05, price: 0, excludeTax: 0, includeTax: 0 },
            },
            reloadPrice() {},
        },
    });
    const instance = productInstance('20', {
        childPrices: {
            201: { price: '0.0000', oldPrice: '0.0000' },
            202: { price: '3.3300', oldPrice: '3.3300' },
        },
        fromPrice: { price: '0.0000', oldPrice: '0.0000' },
        taxConfig: {
            includeTax: false,
            showIncludeTax: true,
            showBothPrices: false,
            currentTax: 0,
            defaultTax: 0,
            pricePrecision: 2,
        },
    });

    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);

    assert.equal(price, 3.33);
    assert.ok(Math.abs(harness.sandbox.opConfig.config[10].price - 0.034965) < 1e-12);
    assert.equal(harness.sandbox.opConfig.config[10].excludeTax, 0.03);
    assert.equal(harness.sandbox.opConfig.config[10].includeTax, 0.03);
});

test('reloadPrice keeps tax ratios for percent custom options when the previous child price is zero', () => {
    const harness = createProductHarness({
        opConfig: {
            config: {
                10: { type: 'percent', priceValue: 10, price: 0, excludeTax: 0, includeTax: 0 },
            },
            reloadPrice() {},
        },
    });

    const instance = productInstance('20', {
        childPrices: {
            201: { price: '0.0000', oldPrice: '0.0000' },
            202: { price: '18.0000', oldPrice: '20.0000' },
        },
        fromPrice: { price: '0.0000', oldPrice: '0.0000' },
        taxConfig: {
            includeTax: false,
            showIncludeTax: true,
            showBothPrices: false,
            currentTax: 22,
            defaultTax: 22,
        },
    });

    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);

    assert.equal(price, 18);
    assert.equal(harness.sandbox.opConfig.config[10].price, 1.8);
    assert.equal(harness.sandbox.opConfig.config[10].excludeTax, 1.8);
    assert.equal(harness.sandbox.opConfig.config[10].includeTax, 2.2);
});

test('reloadPrice keeps a zero origin tax rate for tax-inclusive percent options', () => {
    const harness = createProductHarness({
        opConfig: {
            config: {
                10: { type: 'percent', priceValue: 10, price: 0, excludeTax: 0, includeTax: 0 },
            },
            reloadPrice() {},
        },
    });

    const instance = productInstance('20', {
        childPrices: {
            201: { price: '0.0000', oldPrice: '0.0000' },
            202: { price: '100.0000', oldPrice: '100.0000' },
        },
        fromPrice: { price: '0.0000', oldPrice: '0.0000' },
        taxConfig: {
            includeTax: true,
            showIncludeTax: true,
            showBothPrices: false,
            currentTax: 22,
            defaultTax: 0,
        },
    });

    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);

    assert.equal(price, 100);
    assert.equal(harness.sandbox.opConfig.config[10].price, 10);
    assert.equal(harness.sandbox.opConfig.config[10].excludeTax, 10);
    assert.equal(harness.sandbox.opConfig.config[10].includeTax, 12.2);
});

test('reloadPrice rounds included tax before subtracting it from a tax-inclusive percent option', () => {
    const harness = createProductHarness({
        opConfig: {
            config: {
                10: { type: 'percent', priceValue: 10, price: 0, excludeTax: 0, includeTax: 0 },
            },
            reloadPrice() {},
        },
    });

    const instance = productInstance('20', {
        childPrices: {
            201: { price: '0.0000', oldPrice: '0.0000' },
            202: { price: '25.5000', oldPrice: '25.5000' },
        },
        fromPrice: { price: '0.0000', oldPrice: '0.0000' },
        taxConfig: {
            includeTax: true,
            showIncludeTax: false,
            showBothPrices: true,
            currentTax: 20,
            defaultTax: 20,
            pricePrecision: 2,
        },
    });

    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);

    assert.equal(price, 25.5);
    assert.equal(harness.sandbox.opConfig.config[10].price, 2.55);
    assert.equal(harness.sandbox.opConfig.config[10].excludeTax, 2.12);
    assert.equal(harness.sandbox.opConfig.config[10].includeTax, 2.55);
});

test('reloadPrice rounds each applied tax rate separately for percent options', () => {
    const harness = createProductHarness({
        opConfig: {
            config: {
                10: { type: 'percent', priceValue: 10, price: 0, excludeTax: 0, includeTax: 0 },
            },
            reloadPrice() {},
        },
    });

    const instance = productInstance('20', {
        childPrices: {
            201: { price: '0.0000', oldPrice: '0.0000' },
            202: { price: '25.5000', oldPrice: '25.5000' },
        },
        fromPrice: { price: '0.0000', oldPrice: '0.0000' },
        taxConfig: {
            includeTax: false,
            showIncludeTax: true,
            showBothPrices: false,
            currentTax: 8,
            defaultTax: 8,
            pricePrecision: 2,
            appliedRates: [{ percent: 5 }, { percent: 3 }],
        },
    });

    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);

    assert.equal(price, 25.5);
    assert.equal(harness.sandbox.opConfig.config[10].price, 2.55);
    assert.equal(harness.sandbox.opConfig.config[10].excludeTax, 2.55);
    assert.equal(harness.sandbox.opConfig.config[10].includeTax, 2.76);
});

test('reloadPrice computes percent option tax from rates instead of rounded previous amounts', () => {
    const harness = createProductHarness({
        opConfig: {
            config: {
                10: { type: 'percent', priceValue: 10, price: 0.3, excludeTax: 0.3, includeTax: 0.37 },
            },
            reloadPrice() {},
        },
    });

    const instance = productInstance('20', {
        childPrices: {
            201: { price: '3.0000', oldPrice: '3.0000' },
            202: { price: '100.0000', oldPrice: '100.0000' },
        },
        fromPrice: { price: '3.0000', oldPrice: '3.0000' },
        taxConfig: {
            includeTax: false,
            showIncludeTax: true,
            showBothPrices: false,
            currentTax: 22,
            defaultTax: 22,
        },
    });

    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);

    assert.equal(price, 100);
    assert.equal(harness.sandbox.opConfig.config[10].price, 10);
    assert.equal(harness.sandbox.opConfig.config[10].excludeTax, 10);
    assert.equal(harness.sandbox.opConfig.config[10].includeTax, 12.2);
});

test('reloadPrice keeps tax-inclusive ratios for percent custom options from a free child', () => {
    const harness = createProductHarness({
        opConfig: {
            config: {
                10: { type: 'percent', priceValue: 10, price: 0, excludeTax: 0, includeTax: 0 },
            },
            reloadPrice() {},
        },
    });

    const instance = productInstance('20', {
        taxConfig: {
            includeTax: true,
            showIncludeTax: true,
            showBothPrices: false,
            currentTax: 22,
            defaultTax: 22,
        },
    });

    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);

    assert.equal(price, 18);
    assert.equal(harness.sandbox.opConfig.config[10].price, 1.8);
    assert.equal(harness.sandbox.opConfig.config[10].excludeTax, 1.48);
    assert.equal(harness.sandbox.opConfig.config[10].includeTax, 1.8);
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

test('reloadPrice synchronizes child quantity increments in MAP mode without child prices', () => {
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
    const container = { inserted: [], insertBefore(element, anchor) { this.inserted.push({ element, anchor }); } };
    const anchor = { parentElement: container };
    const harness = createProductHarness({
        qtyInputs: [qtyInput],
        noticeAnchor: anchor,
    });
    const options = {
        childPrices: null,
        childQtyIncrements: { 202: '2' },
        labels: { qtyIncrements: 'Increments of %s.' },
    };

    const selected = productInstance('20', options);
    const result = harness.sandbox.Product.Config.prototype.reloadPrice.call(selected);

    assert.equal(result, 123);
    assert.equal(harness.originalCalls.length, 1);
    assert.equal(qtyInput.value, '2');
    assert.equal(attrs.step, '2');
    assert.equal(attrs.min, '2');
    assert.equal(attrs['data-qty-increments'], '2');
    assert.equal(container.inserted[0].element.hidden, false);
    assert.equal(container.inserted[0].element.textContent, 'Increments of 2.');

    const other = productInstance('10', options);
    harness.sandbox.Product.Config.prototype.reloadPrice.call(other);
    assert.equal(harness.originalCalls.length, 2);
    assert.equal(qtyInput.value, '1');
    assert.equal('step' in attrs, false);
    assert.equal('min' in attrs, false);
    assert.equal('data-qty-increments' in attrs, false);
    assert.equal(container.inserted[0].element.hidden, true);
});

test('reloadPrice delegates to the original implementation without child prices', () => {
    const harness = createProductHarness();
    const instance = productInstance('', { childPrices: null });

    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);

    assert.equal(price, 123);
    assert.equal(harness.originalCalls.length, 1);
});

test('reloadPrice passes the selected child tier price deltas to OptionsPrice', () => {
    const harness = createProductHarness({});
    const instance = productInstance('20', {
        childPrices: {
            201: { price: '10.0000', oldPrice: '10.0000', tierPrices: [-1], tierPricesInclTax: [-1.2] },
            202: { price: '100.0000', oldPrice: '100.0000', tierPrices: [-20], tierPricesInclTax: [-24] },
        },
        fromPrice: { price: '10.0000', oldPrice: '10.0000' },
    });

    const price = harness.sandbox.Product.Config.prototype.reloadPrice.call(instance);

    assert.equal(price, 100);
    assert.deepEqual(harness.optionsPrice.tierPrices, [-20]);
    assert.deepEqual(harness.optionsPrice.tierPricesInclTax, [-24]);

    const incomplete = productInstance('', {
        childPrices: {
            201: { price: '10.0000', oldPrice: '10.0000', tierPrices: [-1], tierPricesInclTax: [-1.2] },
            202: { price: '100.0000', oldPrice: '100.0000', tierPrices: [-20], tierPricesInclTax: [-24] },
        },
        fromPrice: { price: '10.0000', oldPrice: '10.0000' },
    });
    harness.sandbox.Product.Config.prototype.reloadPrice.call(incomplete);
    assert.deepEqual(Array.from(harness.optionsPrice.tierPrices), []);
    assert.deepEqual(Array.from(harness.optionsPrice.tierPricesInclTax), []);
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
